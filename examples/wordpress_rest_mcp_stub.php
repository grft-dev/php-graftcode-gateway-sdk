<?php

declare(strict_types=1);

/**
 * Illustrates how a WooCommerce plugin could expose MCP via register_rest_route (POC stub).
 *
 * Not a WordPress plugin on its own — wire init() on first request per worker (static flag).
 */

// register_rest_route('graftcode/v1', '/mcp', [
//     'methods' => 'POST',
//     'callback' => 'graftcode_handle_mcp_request',
//     'permission_callback' => '__return_true', // replace with auth in production
// ]);

function graftcode_handle_mcp_request(WP_REST_Request $request): WP_REST_Response
{
    static $initialized = false;
    if (!$initialized) {
        \Graftcode\Gateway\McpRequestHost::init(get_option('graftcode_gateway_args_json'));
        $initialized = true;
    }

    $body = $request->get_body();
    $sessionId = $request->get_header('Mcp-Session-Id');
    $result = \Graftcode\Gateway\McpRequestHost::handle($body, $sessionId !== '' ? $sessionId : null);

    $response = new WP_REST_Response($result->body, $result->httpStatus);
    $response->header('Content-Type', 'application/json');
    if ($result->mcpSessionId !== null) {
        $response->header('Mcp-Session-Id', $result->mcpSessionId);
    }
    if ($result->mcpProtocolVersion !== null) {
        $response->header('MCP-Protocol-Version', $result->mcpProtocolVersion);
    }
    return $response;
}