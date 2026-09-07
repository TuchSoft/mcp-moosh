#!/usr/bin/env python3
"""Dynamic FastMCP server exposing the installed moosh command catalog.

Configuration is supplied with MOOSH_MCP_SITES as JSON:
[
  {"id": "prod", "name": "Production", "url": "https://moodle.example/bridge.php", "api_secret": "..."},
  {"id": "stage", "name": "Staging", "url": "https://stage.example/bridge.php", "api_secret": "..."}
]

Filtering can be configured with:
  MOOSH_MCP_ALLOW_TOOLS   comma-separated names/globs
  MOOSH_MCP_BLOCK_TOOLS   comma-separated names/globs
  MOOSH_MCP_ALLOW_GROUPS  comma-separated groups
  MOOSH_MCP_BLOCK_GROUPS  comma-separated groups

The MCP server itself does not know Moodle credentials. The bridge secret only
travels in the HTTPS request header X-Moosh-Key.
"""
from __future__ import annotations

import fnmatch
import inspect
import json
import os
import re
from dataclasses import dataclass
from typing import Any, Optional, get_type_hints

import httpx
from fastmcp import FastMCP
from fastmcp.tools import Tool


mcp = FastMCP("Moosh MCP")


@dataclass(frozen=True)
class Site:
    site_id: str
    name: str
    url: str
    api_secret: str


class BridgeError(RuntimeError):
    pass


def _csv_env(name: str) -> list[str]:
    return [x.strip() for x in os.getenv(name, "").split(",") if x.strip()]


def _load_sites() -> dict[str, Site]:
    raw = os.getenv("MOOSH_MCP_SITES", "")
    if not raw:
        raise RuntimeError("MOOSH_MCP_SITES is required")
    try:
        items = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise RuntimeError(f"MOOSH_MCP_SITES is not valid JSON: {exc}") from exc
    if not isinstance(items, list) or not items:
        raise RuntimeError("MOOSH_MCP_SITES must be a non-empty JSON array")
    sites: dict[str, Site] = {}
    for item in items:
        if not isinstance(item, dict):
            raise RuntimeError("Each MOOSH_MCP_SITES item must be an object")
        site_id = str(item.get("id") or item.get("site_id") or "").strip()
        name = str(item.get("name") or site_id).strip()
        url = str(item.get("url") or "").strip()
        secret = str(item.get("api_secret") or "")
        if not site_id or not url or not secret:
            raise RuntimeError("Each site needs id, url and api_secret")
        if site_id in sites:
            raise RuntimeError(f"Duplicate site id: {site_id}")
        sites[site_id] = Site(site_id, name, url, secret)
    return sites


SITES = _load_sites()
ALLOW_TOOLS = _csv_env("MOOSH_MCP_ALLOW_TOOLS")
BLOCK_TOOLS = _csv_env("MOOSH_MCP_BLOCK_TOOLS")
ALLOW_GROUPS = {x.lower() for x in _csv_env("MOOSH_MCP_ALLOW_GROUPS")}
BLOCK_GROUPS = {x.lower() for x in _csv_env("MOOSH_MCP_BLOCK_GROUPS")}
BRIDGE_TIMEOUT = float(os.getenv("MOOSH_MCP_BRIDGE_TIMEOUT", "120"))


def _allowed(name: str, group: str) -> bool:
    g = group.lower()
    if ALLOW_GROUPS and g not in ALLOW_GROUPS:
        return False
    if g in BLOCK_GROUPS:
        return False
    if ALLOW_TOOLS and not any(fnmatch.fnmatch(name, p) for p in ALLOW_TOOLS):
        return False
    if any(fnmatch.fnmatch(name, p) for p in BLOCK_TOOLS):
        return False
    return True


def _request(site: Site, payload: dict[str, Any]) -> dict[str, Any]:
    headers = {"X-Moosh-Key": site.api_secret, "Accept": "application/json", "Content-Type": "application/json"}
    try:
        with httpx.Client(timeout=BRIDGE_TIMEOUT, follow_redirects=False) as client:
            response = client.post(site.url, headers=headers, json=payload)
    except httpx.HTTPError as exc:
        raise BridgeError(f"Bridge request failed for site '{site.site_id}': {exc}") from exc
    try:
        data = response.json()
    except ValueError as exc:
        raise BridgeError(f"Bridge returned non-JSON HTTP {response.status_code}") from exc
    if response.status_code >= 400:
        raise BridgeError(str(data.get("error", f"HTTP {response.status_code}")))
    if not isinstance(data, dict):
        raise BridgeError("Bridge returned an invalid response")
    return data


def _status_for(site: Site) -> dict[str, Any]:
    data = _request(site, {"mode": "status"})
    status = data.get("status")
    if not isinstance(status, dict):
        raise BridgeError("Bridge status response is missing status")
    return status


def _schema_for(site: Site) -> list[dict[str, Any]]:
    data = _request(site, {"mode": "schema"})
    schema = data.get("schema")
    if not isinstance(schema, dict) or not isinstance(schema.get("commands"), list):
        if data.get("code") == "moosh_missing" or data.get("error") and "not installed" in str(data.get("error")).lower():
            return []
        raise BridgeError("Bridge schema response is missing commands")
    return schema["commands"]


def _python_name(name: str, used: set[str]) -> str:
    value = re.sub(r"[^0-9A-Za-z_]", "_", name).strip("_") or "arg"
    if value[0].isdigit():
        value = "arg_" + value
    if value in {"site_id", "args", "options", "global_options"}:
        value += "_value"
    base = value
    n = 2
    while value in used:
        value = f"{base}_{n}"
        n += 1
    used.add(value)
    return value


def _annotation_for(option: dict[str, Any]) -> Any:
    if not option.get("takes_value"):
        return bool
    if option.get("repeatable"):
        return list[str]
    option_type = str(option.get("type") or "").lower()
    if option_type in {"i", "int", "integer"}:
        return int
    if option_type in {"f", "float", "double"}:
        return float
    return str


def _default_for(option: dict[str, Any]) -> Any:
    if not option.get("takes_value"):
        default = option.get("default")
        return bool(default) if default is not None else False
    if option.get("default") is not None:
        return option["default"]
    return None


def _make_signature(command: dict[str, Any]) -> tuple[inspect.Signature, dict[str, str], dict[str, str]]:
    params: list[inspect.Parameter] = [
        inspect.Parameter("site_id", inspect.Parameter.POSITIONAL_OR_KEYWORD, annotation=str),
    ]
    option_map: dict[str, str] = {}
    arg_map: dict[str, str] = {}
    used = {"site_id"}

    named_args = command.get("arguments", []) or []
    min_args = int(command.get("min_arguments") or 0)
    for index, arg in enumerate(named_args, 1):
        raw_name = str(arg.get("name") or f"argument_{index}")
        py_name = _python_name(raw_name, used)
        arg_map[py_name] = raw_name
        default = inspect.Parameter.empty if index <= min_args else None
        params.append(
            inspect.Parameter(
                py_name,
                inspect.Parameter.POSITIONAL_OR_KEYWORD,
                default=default,
                annotation=str,
            )
        )

    max_args = command.get("max_arguments")
    if max_args is not None and int(max_args) > len(named_args):
        py_name = _python_name("extra_args", used)
        arg_map[py_name] = "__extra__"
        params.append(inspect.Parameter(py_name, inspect.Parameter.POSITIONAL_OR_KEYWORD, default=None, annotation=list[str]))

    for option in command.get("options", []):
        long_name = str(option.get("long") or "").strip()
        if not long_name:
            continue
        py_name = _python_name(long_name, used)
        option_map[py_name] = long_name
        default = _default_for(option)
        params.append(
            inspect.Parameter(
                py_name,
                inspect.Parameter.POSITIONAL_OR_KEYWORD,
                default=default,
                annotation=_annotation_for(option),
            )
        )

    params.extend([
        inspect.Parameter("global_verbose", inspect.Parameter.POSITIONAL_OR_KEYWORD, default=False, annotation=bool),
        inspect.Parameter("global_performance", inspect.Parameter.POSITIONAL_OR_KEYWORD, default=False, annotation=bool),
        inspect.Parameter("global_no_login", inspect.Parameter.POSITIONAL_OR_KEYWORD, default=False, annotation=bool),
        inspect.Parameter("global_user", inspect.Parameter.POSITIONAL_OR_KEYWORD, default=None, annotation=Optional[str]),
        inspect.Parameter("global_config_overrides", inspect.Parameter.POSITIONAL_OR_KEYWORD, default=None, annotation=Optional[dict[str, str]]),
    ])
    return inspect.Signature(params), option_map, arg_map


def _make_tool(command: dict[str, Any]) -> Tool:
    command_name = str(command["name"])
    group = str(command.get("group") or "system")
    sig, option_map, arg_map = _make_signature(command)
    tool_name = f"moosh_{re.sub(r'[^0-9A-Za-z_]', '_', command_name)}"
    description = str(command.get("description") or f"Execute moosh command {command_name}.")

    # FastMCP expects an explicit callable signature. Build a real Python function whose
    # parameters correspond to the dynamically discovered schema; this avoids relying on
    # *args/**kwargs, which FastMCP intentionally does not expose as tool parameters.
    parameter_chunks = []
    for parameter in sig.parameters.values():
        default = ""
        if parameter.default is not inspect.Parameter.empty:
            default = " = " + repr(parameter.default)
        parameter_chunks.append(parameter.name + default)
    source = "def _generated(" + ", ".join(parameter_chunks) + "):\n    return __dispatch(locals())"

    def dispatch(local_values: dict[str, Any]) -> dict[str, Any]:
        values = dict(local_values)
        site_id = str(values.pop("site_id"))
        site = SITES.get(site_id)
        if site is None:
            raise ValueError(f"Unknown site_id '{site_id}'. Available sites: {', '.join(sorted(SITES))}")
        options: dict[str, Any] = {}
        global_options: dict[str, Any] = {}
        positional: list[str] = []

        for py_name, long_name in option_map.items():
            if py_name not in values:
                continue
            value = values[py_name]
            default = sig.parameters[py_name].default
            if value == default or value is None:
                continue
            options[long_name] = value

        for key in ("global_verbose", "global_performance", "global_no_login", "global_user", "global_config_overrides"):
            if key not in values:
                continue
            value = values[key]
            default = sig.parameters[key].default
            if value != default and value is not None:
                global_options[{"global_config_overrides": "config_overrides"}.get(key, key.removeprefix("global_"))] = value

        for py_name, raw_name in arg_map.items():
            if py_name not in values:
                continue
            value = values[py_name]
            if raw_name == "__extra__":
                if value:
                    positional.extend(str(x) for x in value)
            elif value is not None:
                positional.append(str(value))

        result = _request(site, {
            "mode": "execute",
            "command": command_name,
            "options": options,
            "args": positional,
            "global_options": global_options,
        })
        execution = result.get("result", {})
        if not isinstance(execution, dict):
            return result
        return {
            "site_id": site_id,
            "site_name": site.name,
            "command": command_name,
            "group": group,
            "ok": bool(result.get("ok")),
            "exit_code": execution.get("exit_code"),
            "stdout": execution.get("stdout", ""),
            "stderr": execution.get("stderr", ""),
            "duration_ms": execution.get("duration_ms"),
        }

    namespace = {"__dispatch": dispatch}
    exec(source, namespace)
    implementation = namespace["_generated"]
    implementation.__name__ = tool_name
    implementation.__doc__ = (
        f"{description}\n\n"
        f"Moosh command: {command_name}. Always provide site_id for the target Moodle environment."
    )
    implementation.__annotations__ = {p.name: p.annotation for p in sig.parameters.values()}
    implementation.__annotations__["return"] = dict[str, Any]

    return Tool.from_function(
        implementation,
        name=tool_name,
        description=implementation.__doc__,
        tags={group, "moosh"},
        meta={"moosh_command": command_name, "group": group},
    )


def _make_status_tool() -> Tool:
    def moosh_status(site_id: str) -> dict[str, Any]:
        """Return bridge, Moodle, and moosh installation status for a site."""
        site = SITES.get(site_id)
        if site is None:
            raise ValueError(f"Unknown site_id '{site_id}'. Available sites: {', '.join(sorted(SITES))}")
        status = _status_for(site)
        status["site_id"] = site_id
        status["site_name"] = site.name
        return status

    return Tool.from_function(
        moosh_status,
        name="moosh_status",
        description="Check whether the remote bridge has moosh installed and whether automatic installation is enabled.",
        tags={"system", "moosh", "bootstrap"},
    )


def _make_install_tool() -> Tool:
    def moosh_install(site_id: str, branch: Optional[str] = None, repo: Optional[str] = None) -> dict[str, Any]:
        """Install moosh on the remote Moodle server if it is missing. The bridge must explicitly enable installation."""
        site = SITES.get(site_id)
        if site is None:
            raise ValueError(f"Unknown site_id '{site_id}'. Available sites: {', '.join(sorted(SITES))}")
        payload: dict[str, Any] = {"mode": "install_moosh"}
        if branch:
            payload["branch"] = branch
        if repo:
            payload["repo"] = repo
        result = _request(site, payload)
        return {
            "site_id": site_id,
            "site_name": site.name,
            **result,
        }

    return Tool.from_function(
        moosh_install,
        name="moosh_install",
        description=(
            "Install moosh on the remote Moodle server when it is missing. "
            "The bridge must have MOOSH_BRIDGE_ENABLE_INSTALL=1 and requires git and Composer. "
            "Optional branch/repo override the bridge defaults."
        ),
        tags={"system", "moosh", "bootstrap"},
    )


def _register_all() -> int:
    mcp.add_tool(_make_status_tool())
    mcp.add_tool(_make_install_tool())

    # The same moosh command can have slightly different metadata on different Moodle
    # versions. Union those catalogs so a single MCP tool can route to any site_id.
    merged: dict[str, dict[str, Any]] = {}
    for site in SITES.values():
        try:
            site_status = _status_for(site)
        except Exception:
            # Keep bootstrap tools available even when a remote bridge is temporarily
            # unavailable; regular command tools for that site will naturally fail at call time.
            continue
        if not site_status.get("moosh_installed"):
            continue
        try:
            commands = _schema_for(site)
        except Exception:
            continue
        for command in commands:
            name = str(command.get("name") or "")
            group = str(command.get("group") or "system")
            if not name or not _allowed(name, group):
                continue
            current = merged.get(name)
            if current is None:
                merged[name] = {
                    **command,
                    "options": list(command.get("options", [])),
                    "arguments": list(command.get("arguments", [])),
                }
                continue
            current["description"] = current.get("description") or command.get("description")
            current["group"] = current.get("group") or group
            current["min_arguments"] = max(int(current.get("min_arguments") or 0), int(command.get("min_arguments") or 0))
            current["max_arguments"] = max(int(current.get("max_arguments") or 0), int(command.get("max_arguments") or 0))
            existing_opts = {str(x.get("long")): x for x in current.get("options", [])}
            for option in command.get("options", []):
                existing_opts.setdefault(str(option.get("long")), option)
            current["options"] = list(existing_opts.values())
            existing_args = {str(x.get("name")): x for x in current.get("arguments", [])}
            for arg in command.get("arguments", []):
                existing_args.setdefault(str(arg.get("name")), arg)
            current["arguments"] = list(existing_args.values())

    count = 2
    for command in sorted(merged.values(), key=lambda item: str(item.get("name"))):
        mcp.add_tool(_make_tool(command))
        count += 1
    return count


_REGISTERED = 0 if os.getenv("MOOSH_MCP_SKIP_DISCOVERY", "0") == "1" else _register_all()


if __name__ == "__main__":
    mcp.run()
