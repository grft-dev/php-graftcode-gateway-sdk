# graftcode-gateway-sdk

This package provides SDK for Graftcode Gateway.

Requirements:

- PHP FFI extension enabled

## MCP request passthrough (POC)

For WordPress-style hosting (one HTTP request at a time, no open MCP ports), use `McpRequestHost`
after building `graftcode_gateway_api` from `graftcode-gateway` branch `feature/mcp-request-handler-poc`
and copying the library into `native/<OS>/<ARCH>/lib/`.

```php
use Graftcode\Gateway\McpRequestHost;

McpRequestHost::init($argsJsonUtf8);
$response = McpRequestHost::handle($jsonRpcBody, $mcpSessionId);
// Map $response->httpStatus, body, mcpSessionId to your REST response headers.
McpRequestHost::shutdown();
```

CLI demo:

```bash
php examples/mcp_request_poc.php /path/to/Module.dll netcore
```

See `examples/wordpress_rest_mcp_stub.php` for a `register_rest_route` sketch.
