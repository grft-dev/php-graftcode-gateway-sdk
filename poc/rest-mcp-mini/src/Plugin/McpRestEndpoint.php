<?php

declare(strict_types=1);

namespace Graftcode\McpRequestPoc\Plugin;

use Graftcode\Gateway\McpHttpResponse;
use Graftcode\Gateway\McpRequestHost;
use Throwable;

/**
 * Maps one HTTP POST (WordPress REST or standalone router) to gg_mcp_handle().
 */
final class McpRestEndpoint
{
    public static function handlePost(string $rawBody, ?string $mcpSessionId): McpHttpResponse
    {
        GatewayBootstrap::ensureInitialized();
        return McpRequestHost::handle($rawBody, $mcpSessionId);
    }

    /**
     * Emit headers/body for plain PHP SAPI (mini server). WP plugins use {@see WooCommerceGatewayPlugin::registerRestRoute()}.
     */
    public static function sendHttpResponse(McpHttpResponse $result): void
    {
        http_response_code($result->httpStatus);
        header('Content-Type: application/json; charset=utf-8');
        if ($result->mcpProtocolVersion !== null && $result->mcpProtocolVersion !== '') {
            header('MCP-Protocol-Version: ' . $result->mcpProtocolVersion);
        }
        if ($result->mcpSessionId !== null && $result->mcpSessionId !== '') {
            header('Mcp-Session-Id: ' . $result->mcpSessionId);
        }
        echo $result->body;
    }

    public static function sendError(Throwable $error, int $status = 500): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['error' => $error->getMessage()]);
    }
}