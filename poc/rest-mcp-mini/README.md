# REST MCP mini (request-host mode)

Smallest repro: one PHP file acts like `POST /mcp` without running `gg` listeners.

## Prerequisites

1. **Build tools:** CMake + Visual Studio Build Tools (see `graftcode-gateway/scripts/dev-windows-build.ps1` and workspace `d:\GRAFTCODE\.tools\README.md`).
2. Place **GVFE.zip** and **GMA.zip** in `graftcode-gateway/src/` (from ADO `gg-build-pipeline` artifacts — same as CI).
3. Build `graftcode_gateway_api.dll` from branch `feature/mcp-request-handler-poc`.
4. Copy the DLL to `php-graftcode-gateway-sdk/native/Windows/X64/lib/` (replace the bundled DLL).
3. PHP 8.x with `ext-ffi` enabled.
4. .NET runtime (for `Calculator.dll` sample module).

## Setup

```powershell
cd poc\rest-mcp-mini
copy config.example.json config.json
# Edit config.json: path to your hosted module + CLI flags (same as gg).

composer install
```

## Run

```powershell
$env:GRAFTCODE_GG_ARGS_JSON = Get-Content config.json -Raw
php -S 127.0.0.1:8080 -t public
```

Or rely on `config.json` only (no env var).

## Try MCP

```powershell
curl.exe -sS -X POST "http://127.0.0.1:8080/mcp" `
  -H "Content-Type: application/json" `
  -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"2024-11-05\",\"capabilities\":{},\"clientInfo\":{\"name\":\"curl\",\"version\":\"1\"}}}"
```

Repeat with `Mcp-Session-Id` from response headers for `tools/list`.

## Notes

- One PHP process = one MCP session store (like one php-fpm worker).
- For production WordPress, register the same flow on `register_rest_route` (see `examples/wordpress_rest_mcp_stub.php`).