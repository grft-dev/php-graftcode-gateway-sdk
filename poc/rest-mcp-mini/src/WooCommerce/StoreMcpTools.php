<?php

declare(strict_types=1);

namespace Graftcode\McpRequestPoc\WooCommerce;

/**
 * Example store surface exposed as MCP tools (PHP-hosted, no separate .NET/JAR module).
 * In a real WooCommerce plugin, call wc_get_products(), orders, etc. here.
 */
final class StoreMcpTools
{
    /**
     * @return array{message: string, productCount: int}
     */
    public function listProductsSummary(): array
    {
        if (function_exists('wc_get_products')) {
            $products = wc_get_products(['limit' => 5, 'status' => 'publish']);
            return [
                'message' => 'WooCommerce is available',
                'productCount' => is_array($products) ? count($products) : 0,
            ];
        }

        return [
            'message' => 'WooCommerce not loaded (demo mode)',
            'productCount' => 0,
        ];
    }
}