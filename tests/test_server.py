import importlib
import sys
import types

import pytest


class DummyFastMCP:
    def __init__(self, name):
        self.name = name
        self.tools = []

    def add_tool(self, tool):
        self.tools.append(tool)

    def run(self):
        pass


class DummyTool:
    def __init__(self, fn, **kwargs):
        self.fn = fn
        self.name = kwargs.get("name", fn.__name__)
        self.description = kwargs.get("description", "")
        self.tags = kwargs.get("tags", set())
        self.meta = kwargs.get("meta", {})

    @classmethod
    def from_function(cls, fn, **kwargs):
        return cls(fn, **kwargs)


@pytest.fixture()
def server_module(monkeypatch):
    monkeypatch.setenv(
        "MOOSH_MCP_SITES",
        '[{"id":"prod","name":"Production","url":"https://example.test/mcpbridge.php","api_secret":"secret"}]',
    )
    monkeypatch.setenv("MOOSH_MCP_SKIP_DISCOVERY", "1")

    fake_fastmcp = types.ModuleType("fastmcp")
    fake_fastmcp.FastMCP = DummyFastMCP
    fake_tools = types.ModuleType("fastmcp.tools")
    fake_tools.Tool = DummyTool
    fake_httpx = types.ModuleType("httpx")
    fake_httpx.HTTPError = Exception

    monkeypatch.setitem(sys.modules, "fastmcp", fake_fastmcp)
    monkeypatch.setitem(sys.modules, "fastmcp.tools", fake_tools)
    monkeypatch.setitem(sys.modules, "httpx", fake_httpx)
    sys.modules.pop("server", None)

    module = importlib.import_module("server")
    yield module
    sys.modules.pop("server", None)


def test_allowed_filters(server_module, monkeypatch):
    monkeypatch.setattr(server_module, "ALLOW_TOOLS", ["user_*"])
    monkeypatch.setattr(server_module, "BLOCK_TOOLS", ["user_delete"])
    monkeypatch.setattr(server_module, "ALLOW_GROUPS", {"user"})
    monkeypatch.setattr(server_module, "BLOCK_GROUPS", set())

    assert server_module._allowed("user_create", "user")
    assert not server_module._allowed("user_delete", "user")
    assert not server_module._allowed("course_create", "course")


def test_dynamic_signature_and_dispatch(server_module, monkeypatch):
    command = {
        "name": "user-create",
        "group": "user",
        "description": "Create a user.",
        "arguments": [{"name": "username"}],
        "min_arguments": 1,
        "max_arguments": 1,
        "options": [
            {"long": "email", "takes_value": True, "type": "string", "default": None},
            {"long": "force", "takes_value": False, "default": False},
        ],
    }

    calls = []

    def fake_request(site, payload):
        calls.append((site.site_id, payload))
        return {"ok": True, "result": {"exit_code": 0, "stdout": "created", "stderr": "", "duration_ms": 4}}

    monkeypatch.setattr(server_module, "_request", fake_request)
    tool = server_module._make_tool(command)
    params = list(tool.fn.__signature__.parameters) if hasattr(tool.fn, "__signature__") else list(tool.fn.__annotations__)
    assert "site_id" in params
    assert "username" in params
    assert "email" in params
    assert "force" in params

    result = tool.fn(site_id="prod", username="alice", email="a@example.test", force=True)
    assert result["ok"] is True
    assert calls[0][0] == "prod"
    assert calls[0][1]["command"] == "user-create"
    assert calls[0][1]["args"] == ["alice"]
    assert calls[0][1]["options"] == {"email": "a@example.test", "force": True}


def test_sites_validate_and_load(server_module, monkeypatch):
    monkeypatch.setenv("MOOSH_MCP_SITES", '[{"id":"a","url":"https://a","api_secret":"x"}]')
    sites = server_module._load_sites()
    assert sites["a"].name == "a"


def test_schema_missing_is_empty(server_module, monkeypatch):
    def fake_request(site, payload):
        return {"ok": False, "error": "Moosh is not installed on this Moodle server.", "code": "moosh_missing"}

    monkeypatch.setattr(server_module, "_request", fake_request)
    assert server_module._schema_for(server_module.SITES["prod"]) == []
