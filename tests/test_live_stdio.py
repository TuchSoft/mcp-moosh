#!/usr/bin/env python3
"""Ad-hoc live test: launch server.py over stdio, list tools, call a couple."""
from __future__ import annotations

import asyncio
import json
import os
import sys

from mcp import ClientSession, StdioServerParameters
from mcp.client.stdio import stdio_client


async def main() -> None:
    env = dict(os.environ)
    cmd = env.get("MOOSH_TEST_CMD", ".venv/bin/python")
    script = env.get("MOOSH_TEST_SCRIPT", "server.py")
    params = StdioServerParameters(command=cmd, args=[script], env=env)

    async with stdio_client(params) as (read, write):
        async with ClientSession(read, write) as session:
            await session.initialize()
            tools = await session.list_tools()
            print(f"TOOLS: {len(tools.tools)} registered")
            for t in sorted(tools.tools, key=lambda x: x.name):
                print(f"  {t.name}")

            if len(sys.argv) > 1:
                tool_name = sys.argv[1]
                args_json = sys.argv[2] if len(sys.argv) > 2 else "{}"
                args = json.loads(args_json)
                print(f"\nCALL {tool_name} {args}")
                result = await session.call_tool(tool_name, args)
                print("RESULT:")
                for c in result.content:
                    print(c.text)


if __name__ == "__main__":
    asyncio.run(main())
