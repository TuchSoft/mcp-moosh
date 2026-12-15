# Moosh MCP Bridge

Expose the full [moosh](https://github.com/tmuras/moosh) Moodle CLI as Model Context Protocol (MCP) tools without SSH.

The repository contains:

- `server.py` — a single-file Python FastMCP server.
- `mcpbridge.php` — a single-file REST bridge installed on each Moodle server.
- `requirements.txt` — Python runtime and test dependencies.
- `tests/test_server.py` — Python unit tests.
- `tests/test_mcpbridge.php` — PHP unit tests for the bridge.

## Architecture

```text
MCP client
   |
   | MCP stdio
   v
server.py
   |
   | HTTPS + X-Moosh-Key
   v
mcpbridge.php on Moodle
   |
   +-- Moodle bootstrap
   +-- moosh discovery / schema
   +-- moosh CLI execution
   +-- optional automatic moosh installation
```

There is no SSH requirement.

## Requirements

### MCP host

- Python 3.10+
- `fastmcp`
- `httpx`

### Moodle server

- PHP compatible with the installed Moodle release (PHP 8.0+ is recommended).
- An existing Moodle installation with a readable `config.php`.
- For normal command execution: a moosh checkout with Composer dependencies installed.
- For automatic installation: `git` and Composer available to the PHP/web-server user.

## Install the Python server

```bash
python3 -m venv .venv
. .venv/bin/activate
python -m pip install -r requirements.txt
```

## Install the bridge

Copy `mcpbridge.php` into the Moodle installation, for example:

```text
/var/www/moodle/mcpbridge.php
```

Configure the web server/PHP-FPM environment:

```bash
MOODLE_ROOT=/var/www/moodle
MOOSH_BRIDGE_API_SECRET=<long-random-secret>
```

Optional moosh location settings:

```bash
MOOSH_ROOT=/opt/moosh
MOOSH_INSTALL_DIR=/opt/moosh
```

The bridge will also look in `/opt/moosh`, `/usr/share/moosh`, and `<moodle>/moosh` when these variables are not set.

**Use HTTPS.** The bridge secret is a privileged credential.

## Automatic moosh installation

Automatic installation is deliberately disabled by default.

Enable it on the Moodle server with:

```bash
MOOSH_BRIDGE_ENABLE_INSTALL=1
```

The bridge then exposes the bootstrap operations `status` and `install_moosh` to the Python MCP server.

Example:

```text
moosh_status(site_id="prod")
moosh_install(site_id="prod")
```

The installer clones the configured GitHub repository and runs Composer in the installation directory. It requires `git` and Composer to be executable by the PHP process.

Optional settings:

```bash
MOOSH_REPO=https://github.com/tmuras/moosh.git
MOOSH_BRANCH=master
MOOSH_INSTALL_TIMEOUT=900
```

The bridge accepts repository overrides only when they are HTTPS GitHub URLs.

## Configure multiple Moodle sites

Set `MOOSH_MCP_SITES` to a JSON array:

```bash
export MOOSH_MCP_SITES='[
  {
    "id": "prod",
    "name": "Production",
    "url": "https://moodle.example.com/mcpbridge.php",
    "api_secret": "secret-for-prod"
  },
  {
    "id": "staging",
    "name": "Staging",
    "url": "https://staging.example.com/mcpbridge.php",
    "api_secret": "secret-for-staging"
  }
]'
```

At startup, `server.py` queries each available bridge for its schema and dynamically registers the discovered commands.

Every generated tool has a `site_id` argument, so the same MCP tool can route to different Moodle environments.

## Filtering the exposed catalog

All filtering is configured through environment variables.

```bash
MOOSH_MCP_ALLOW_TOOLS='user_*,course_*'
MOOSH_MCP_BLOCK_TOOLS='*_delete'
MOOSH_MCP_ALLOW_GROUPS='user,course'
MOOSH_MCP_BLOCK_GROUPS='system'
```

Patterns use standard shell-style glob matching.

## Running the MCP server

```bash
. .venv/bin/activate
export MOOSH_MCP_SITES='[...]'
python server.py
```

`server.py` runs FastMCP over its normal stdio transport, so an MCP client can launch it as a subprocess.

Example MCP client configuration shape:

```json
{
  "mcpServers": {
    "moosh": {
      "command": "/absolute/path/to/.venv/bin/python",
      "args": ["/absolute/path/to/server.py"],
      "env": {
        "MOOSH_MCP_SITES": "[{\"id\":\"prod\",\"name\":\"Production\",\"url\":\"https://moodle.example.com/mcpbridge.php\",\"api_secret\":\"...\"}]"
      }
    }
  }
}
```

## Testing

Install the dependencies:

```bash
python3 -m venv .venv
. .venv/bin/activate
python -m pip install -r requirements.txt
```

Run the Python tests:

```bash
pytest -q tests/test_server.py
```

Run the PHP tests:

```bash
php tests/test_mcpbridge.php
```

Run both:

```bash
pytest -q tests/test_server.py
php tests/test_mcpbridge.php
```

The tests are intentionally offline. They exercise schema normalization, filtering, dynamic signature construction, PHP bridge helper behavior, secret validation, install validation, and process execution without connecting to a real Moodle server.

## Security considerations

The bridge can execute arbitrary installed moosh commands. Treat the bridge API secret as a privileged credential.

Recommended deployment controls:

1. HTTPS only.
2. Restrict access at the reverse proxy/firewall to trusted MCP-server IPs where possible.
3. Store secrets outside source control.
4. Keep automatic installation disabled unless it is needed.
5. Use a dedicated moosh installation directory writable only by the intended deployment user.
6. Review which moosh command groups are exposed using the server allow/block filters.

## Troubleshooting

Check the bridge:

```bash
curl -sS -X POST \
  'https://moodle.example.com/mcpbridge.php' \
  -H 'Content-Type: application/json' \
  -H 'X-Moosh-Key: YOUR_SECRET' \
  -d '{"mode":"status"}'
```

A site without moosh should return a successful `status` response with `moosh_installed: false` rather than failing schema discovery. Once installation is enabled, call `moosh_install` and restart the MCP server so it refreshes the command catalog.

## Publishing

A minimal repository is:

```text
moosh-mcp/
├── server.py
├── mcpbridge.php
├── requirements.txt
├── README.md
└── tests/
    ├── test_server.py
    └── test_mcpbridge.php
```

Before publishing, run both test commands and review the API secret handling for your deployment environment.


## License

GNU General Public License v3.0 or later. See [LICENSE](LICENSE).

Copyright 2026 TuchSoft OÜ. `mcpbridge.php` runs inside Moodle and links against Moodle core, so the whole repository is GPL-3.0.
