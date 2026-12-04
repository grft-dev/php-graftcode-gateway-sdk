<?php

declare(strict_types=1);

namespace Graftcode\Gateway;

use RuntimeException;

/**
 * POC: handle MCP JSON-RPC per HTTP request (WordPress REST style) without binding listeners.
 *
 * Requires a GG build that exports gg_init_mcp_host / gg_mcp_handle (request passthrough mode).
 */
final class McpRequestHost
{
    /**
     * Bootstrap gateway runtime on the calling thread (no gg_start worker, no open ports).
     *
     * @param string $argsJsonUtf8 JSON array of CLI tokens, same as GraftcodeGateway::start().
     */
    public static function init(string $argsJsonUtf8): void
    {
        self::ensureGma();
        if (!NativeApi::supportsMcpRequestHost()) {
            throw new RuntimeException(
                'The loaded Graftcode Gateway library does not export MCP request-host APIs; '
                . 'rebuild graftcode_gateway_api from branch feature/mcp-request-handler-poc.'
            );
        }

        if (!NativeApi::hasCallback()) {
            GraftcodeGateway::setCallback();
        }

        $status = NativeApi::initMcpHost(self::ensureHostedRuntime($argsJsonUtf8));
        if ($status !== NativeApi::GG_STATUS_OK) {
            throw new RuntimeException(NativeApi::lastError());
        }
    }

    public static function handle(string $messageUtf8, ?string $mcpSessionId = null): McpHttpResponse
    {
        return NativeApi::mcpHandle($messageUtf8, $mcpSessionId);
    }

    public static function shutdown(): void
    {
        if (!NativeApi::supportsMcpRequestHost()) {
            return;
        }

        $status = NativeApi::shutdownMcpHost();
        if ($status !== NativeApi::GG_STATUS_OK && $status !== NativeApi::GG_STATUS_NOT_STARTED) {
            throw new RuntimeException(NativeApi::lastError());
        }
    }

    private static function ensureGma(): void
    {
        $autoload = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'gma' . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
    }

    private static function ensureHostedRuntime(string $paramsJson): string
    {
        if ($paramsJson === '' || $paramsJson === '{}') {
            return '["--runtime","php"]';
        }

        if (strpos($paramsJson, '"--runtime"') !== false) {
            return $paramsJson;
        }

        if (isset($paramsJson[0]) && $paramsJson[0] === '[') {
            $params = json_decode($paramsJson, true, 512, JSON_THROW_ON_ERROR);
            return json_encode(
                array_merge(['--runtime', 'php'], $params),
                JSON_THROW_ON_ERROR
            );
        }

        return $paramsJson;
    }
}