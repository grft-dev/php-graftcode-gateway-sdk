<?php

declare(strict_types=1);

namespace Graftcode\Gateway;

use HypertubePhpCore\receiver\Receiver;
use RuntimeException;

final class GraftcodeGateway
{
    private const HOSTED_RUNTIME = 'php';

    /**
     * Starts GG with callbacks dispatched directly on GG worker threads.
     *
     * Non-thread-safe PHP (PHP_ZTS false) cannot execute userland code on foreign threads and
     * crashes on the first callback, so start() throws there; use startPolling()/run() from a
     * long-lived CLI process instead.
     *
     * @throws RuntimeException on non-thread-safe PHP
     */
    public static function start(string $argsJsonUtf8): int
    {
        if (!PHP_ZTS) {
            throw new RuntimeException(
                'GraftcodeGateway::start() runs PHP callbacks on GG worker threads, which non-thread-safe PHP '
                . '(PHP_ZTS false) cannot do. Use GraftcodeGateway::startPolling() and serve callbacks with '
                . 'poll()/waitForExit(), or GraftcodeGateway::run().'
            );
        }

        return self::startNative($argsJsonUtf8);
    }

    private static function startNative(string $argsJsonUtf8): int
    {
        self::ensureGma();
        if (!NativeApi::hasCallback()) {
            self::setCallback();
        }
        return NativeApi::start(self::ensureHostedRuntime($argsJsonUtf8));
    }

    /**
     * Starts GG in thread-affine poll mode: send-command callbacks are queued by GG and
     * executed on this PHP thread whenever poll() or waitForExit() is called.
     * Requires a GG build newer than 1.4.12 and a long-lived PHP CLI process.
     */
    public static function startPolling(string $argsJsonUtf8): int
    {
        if (!NativeApi::supportsPolling()) {
            throw new RuntimeException(
                'The loaded Graftcode Gateway library does not support poll mode '
                . '(gg_set_callback_dispatch_mode/gg_poll); a GG build newer than 1.4.12 is required.'
            );
        }

        NativeApi::setCallbackDispatchMode(NativeApi::GG_CALLBACK_DISPATCH_QUEUED);
        return self::startNative($argsJsonUtf8);
    }

    /**
     * Executes pending GG callbacks on the calling thread (poll mode only).
     *
     * @return int number of executed callbacks
     */
    public static function poll(int $timeoutMs = 0): int
    {
        return NativeApi::poll($timeoutMs);
    }

    /**
     * Starts GG in poll mode and serves callbacks on this thread until GG exits.
     *
     * @return array{status: int, exitCode: int}
     */
    public static function run(string $argsJsonUtf8): array
    {
        $status = self::startPolling($argsJsonUtf8);
        if ($status !== NativeApi::GG_STATUS_OK) {
            throw new RuntimeException(NativeApi::lastError());
        }

        // gg_wait() executes queued callbacks while waiting.
        return self::waitForExit();
    }

    /**
     * Handles one MCP JSON-RPC request (the body of a POST to /mcp) without a network server.
     * Start GG with --singleRequest first, in poll mode for non-ZTS PHP; host callbacks of the
     * request are executed on this thread while it waits (in poll mode) or on a GG thread (ZTS PHP, start()).
     * The status is the HTTP status: 200, 202, 403, 404 (GG started with --mcp=0) or 500.
     *
     * @return array{status: int, body: string, sessionId: string, protocolVersion: string}
     */
    public static function handleMcp(string $body, string $sessionId = ''): array
    {
        return NativeApi::mcpHandle($body, $sessionId);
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
            return '["--runtime","' . self::HOSTED_RUNTIME . '"]';
        }

        if (strpos($paramsJson, '"--runtime"') !== false) {
            return $paramsJson;
        }

        if (isset($paramsJson[0]) && $paramsJson[0] === '[') {
            $params = json_decode($paramsJson, true, 512, JSON_THROW_ON_ERROR);
            return json_encode(
                array_merge(['--runtime', self::HOSTED_RUNTIME], $params),
                JSON_THROW_ON_ERROR
            );
        }

        return $paramsJson;
    }

    public static function stop(): int
    {
        return NativeApi::stop();
    }

    /**
     * @return array{status: int, exitCode: int}
     */
    public static function waitForExit(): array
    {
        return NativeApi::waitForExit();
    }

    public static function setCallback(?callable $handler = null): void
    {
        NativeApi::setCallback($handler ?? static function (string $request): string {
            $response = Receiver::sendCommand($request);
            if ($response === '') {
                throw new RuntimeException('Hypertube Receiver returned an empty response');
            }

            return $response;
        });
    }
}
