<?php

declare(strict_types=1);

namespace Graftcode\McpRequestPoc\Plugin;

use Graftcode\Gateway\McpHttpResponse;

/**
 * Drop-in sketch for a WooCommerce plugin: register MCP on WP REST, no gg listener port.
 *
 * In wp plugin main file:
 *   WooCommerceGatewayPlugin::registerHooks();
 */
final class WooCommerceGatewayPlugin
{
    public const REST_NAMESPACE = 'graftcode/v1';
    public const REST_ROUTE = '/mcp';

    public static function registerHooks(): void
    {
        add_action('rest_api_init', [self::class, 'registerRestRoute']);
    }

    public static function registerRestRoute(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::REST_ROUTE, [
            'methods' => 'POST',
            'callback' => [self::class, 'handleRestRequest'],
            'permission_callback' => [self::class, 'authorizeRequest'],
        ]);
    }

    /**
     * @param mixed $request WP_REST_Request when running inside WordPress
     */
    public static function handleRestRequest($request): object
    {
        $body = method_exists($request, 'get_body') ? $request->get_body() : '';
        $session = method_exists($request, 'get_header') ? $request->get_header('Mcp-Session-Id') : null;
        $sessionId = is_string($session) && $session !== '' ? $session : null;

        $result = McpRestEndpoint::handlePost($body, $sessionId);
        return self::toWpRestResponse($result);
    }

    /** @return bool|\WP_Error */
    public static function authorizeRequest()
    {
        // POC: open. Production: Application Passwords, OAuth, or signed project key.
        return true;
    }

    private static function toWpRestResponse(McpHttpResponse $result): object
    {
        if (!class_exists('WP_REST_Response')) {
            throw new \RuntimeException('WP_REST_Response is not available outside WordPress');
        }

        $response = new \WP_REST_Response($result->body, $result->httpStatus);
        $response->header('Content-Type', 'application/json; charset=utf-8');
        if ($result->mcpSessionId !== null && $result->mcpSessionId !== '') {
            $response->header('Mcp-Session-Id', $result->mcpSessionId);
        }
        if ($result->mcpProtocolVersion !== null && $result->mcpProtocolVersion !== '') {
            $response->header('MCP-Protocol-Version', $result->mcpProtocolVersion);
        }
        return $response;
    }
}