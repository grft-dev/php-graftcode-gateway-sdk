# REST MCP mini — WooCommerce plugin shape (PHP-hosted)

This POC shows how a **WooCommerce plugin** exposes MCP **without** a separate `gg` process or a hosted **.NET DLL/JAR**. Store logic lives in **PHP classes**; GG runs in **request-host** mode inside the same PHP worker.

## Architecture

```text
MCP client → POST /wp-json/graftcode/v1/mcp
          → WooCommerceGatewayPlugin (PHP)
          → McpRestEndpoint → McpRequestHost::handle()
          → MCP tools call StoreMcpTools (PHP) via GG + Hypertube callback
```

- **`StoreMcpTools`** — your WooCommerce-facing methods (products, orders, …).
- **`GatewayBootstrap`** — lazy `McpRequestHost::init()` per php-fpm worker.
- **`WooCommerceGatewayPlugin`** — `register_rest_route` wiring for WordPress.

The SDK ships **`graftcode_gateway_api`** under `native/` (FFI). You replace it only when upgrading GG — not a per-store “local Calculator.dll”.

## Setup

```powershell
cd poc\rest-mcp-mini
copy config.example.json config.json   # optional; defaults to PHP + StoreMcpTools
composer install
```

Requires PHP 8+ with **FFI**, and a GG build that exports `gg_init_mcp_host` (branch `feature/mcp-request-handler-poc`).

## Run without WordPress (smoke)

```powershell
php -S 127.0.0.1:8080 -t public
```

## Use inside a WooCommerce plugin

```php
// In your plugin bootstrap:
\Graftcode\McpRequestPoc\Plugin\WooCommerceGatewayPlugin::registerHooks();
```

Or call `McpRestEndpoint::handlePost()` from your own REST callback.

Add MCP tools by extending PHP classes and listing them in `config.json` `--types` (or `GatewayBootstrap::defaultGatewayArgsJson()`).

## Try MCP

```powershell
curl.exe -sS -X POST "http://127.0.0.1:8080/mcp" `
  -H "Content-Type: application/json" `
  -d "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"initialize\",\"params\":{\"protocolVersion\":\"2024-11-05\",\"capabilities\":{},\"clientInfo\":{\"name\":\"curl\",\"version\":\"1\"}}}"
```

Then `tools/list` with `Mcp-Session-Id` from response headers.

## Notes

- **No sidecar / no extra port** — same model as WooCommerce REST.
- **Zevio / paid tools** — add `--paymentConfig` to the JSON args array when ready.
- **FPM:** one worker = one MCP session table; use sticky sessions or shared cache if clients round-robin workers.