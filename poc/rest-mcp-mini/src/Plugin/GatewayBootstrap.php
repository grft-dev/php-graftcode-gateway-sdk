<?php

declare(strict_types=1);

namespace Graftcode\McpRequestPoc\Plugin;

use Graftcode\Gateway\McpRequestHost;
use Graftcode\McpRequestPoc\WooCommerce\StoreMcpTools;

/**
 * One-time GG request-host bootstrap per PHP worker (php-fpm child or built-in server process).
 */
final class GatewayBootstrap
{
    private static bool $initialized = false;

    public static function ensureInitialized(?string $argsJsonUtf8 = null): void
    {
        if (self::$initialized) {
            return;
        }

        class_exists(StoreMcpTools::class);

        if ($argsJsonUtf8 === null || $argsJsonUtf8 === '') {
            $argsJsonUtf8 = self::loadArgsJsonFromConfig();
        }

        McpRequestHost::init($argsJsonUtf8);
        self::$initialized = true;
    }

    public static function defaultGatewayArgsJson(): string
    {
        $toolsClass = StoreMcpTools::class;
        return json_encode(
            [
                '--runtime',
                'php',
                '--types',
                $toolsClass,
                '--GSMU',
                '0',
                '--GV',
                '0',
                '--verbosity',
                'warning',
            ],
            JSON_THROW_ON_ERROR
        );
    }

    private static function loadArgsJsonFromConfig(): string
    {
        $configFile = dirname(__DIR__, 2) . '/config.json';
        if (is_file($configFile)) {
            return (string) file_get_contents($configFile);
        }

        $fromEnv = getenv('GRAFTCODE_GG_ARGS_JSON');
        if ($fromEnv !== false && $fromEnv !== '') {
            return $fromEnv;
        }

        return self::defaultGatewayArgsJson();
    }
}