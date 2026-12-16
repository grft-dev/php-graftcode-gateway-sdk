<?php

declare(strict_types=1);

namespace Graftcode\Gateway;

use FFI;
use RuntimeException;
use Throwable;

final class NativeApi
{
    public const GG_STATUS_OK = 0;
    public const GG_STATUS_INVALID_ARGUMENT = 1;
    public const GG_STATUS_ALREADY_STARTED = 2;
    public const GG_STATUS_NOT_STARTED = 3;
    public const GG_STATUS_INTERNAL_ERROR = 4;
    public const GG_STATUS_START_FAILED = 5;

    /** The gg_api.h version this binding is written for; the loaded library must report the same. */
    public const GG_API_VERSION = 2;

    /** Default: callbacks run directly on the GG worker thread. */
    public const GG_CALLBACK_DISPATCH_DIRECT = 0;
    /** Thread-affine: callbacks run on the thread calling gg_wait()/gg_poll(). */
    public const GG_CALLBACK_DISPATCH_QUEUED = 1;

    private static ?FFI $ffi = null;

    private static ?FFI $cRuntime = null;

    private static ?string $libraryPath = null;

    /** Callback dispatch mode set through setCallbackDispatchMode(); GG starts in DIRECT mode. */
    private static int $dispatchMode = self::GG_CALLBACK_DISPATCH_DIRECT;

    /** @var array<string, FFI|null> optional functions of newer GG builds */
    private static array $optional = [];

    /** @var callable|null */
    private static $sendCommandHandler = null;

    /** @var \Closure|null keeps the FFI callback alive while it is registered */
    private static ?\Closure $callback = null;

    /** gg_start() succeeded and gg_wait() has not returned yet: the shutdown function stops and waits for GG. */
    private static bool $running = false;

    /** gg_stop() was already called, so the shutdown function does not call it again. */
    private static bool $stopRequested = false;

    private static bool $shutdownRegistered = false;

    /** Depth of gg_wait()/gg_poll()/gg_mcp_handle() calls on the stack (the shutdown function cannot wait inside them). */
    private static int $nativeWaitDepth = 0;

    public static function setCallback(callable $handler): void
    {
        self::$sendCommandHandler = $handler;
        $ffi = self::load();

        $callback = static function ($request, $responseOut, $userData): int {
            unset($userData);

            try {
                $handler = self::$sendCommandHandler;
                if ($handler === null) {
                    throw new RuntimeException('send-command handler has not been registered');
                }

                $requestBytes = self::readBuffer($request);
                $responseBytes = $handler($requestBytes);
                self::writeBuffer($responseOut, $responseBytes);
                return self::GG_STATUS_OK;
            } catch (Throwable $error) {
                // Exceptions must not escape an FFI callback.
                self::reportCallbackError($error);
                return self::GG_STATUS_INTERNAL_ERROR;
            }
        };

        $status = $ffi->gg_set_send_command_callback($callback, null);
        if ($status !== self::GG_STATUS_OK) {
            throw new RuntimeException(self::lastError());
        }
        self::$callback = $callback;
    }

    public static function hasCallback(): bool
    {
        return self::$callback !== null;
    }

    /**
     * Whether the loaded GG build supports thread-affine (queued) callback dispatch.
     */
    public static function supportsPolling(): bool
    {
        return self::optional('gg_set_callback_dispatch_mode', 'int32_t gg_set_callback_dispatch_mode(int32_t mode);') !== null
            && self::optional('gg_poll', 'int32_t gg_poll(int32_t timeout_ms, int32_t* processed_count);') !== null;
    }

    public static function setCallbackDispatchMode(int $mode): void
    {
        $ffi = self::optional('gg_set_callback_dispatch_mode', 'int32_t gg_set_callback_dispatch_mode(int32_t mode);');
        if ($ffi === null) {
            throw new RuntimeException(
                'The loaded Graftcode Gateway library does not support gg_set_callback_dispatch_mode(); '
                . 'a GG build newer than 1.4.12 is required for PHP poll mode.'
            );
        }

        $status = (int) $ffi->gg_set_callback_dispatch_mode($mode);
        if ($status !== self::GG_STATUS_OK) {
            throw new RuntimeException(self::lastError());
        }
        self::$dispatchMode = $mode;
    }

    /**
     * Executes queued send-command callbacks on the calling thread (poll mode).
     * Waits up to $timeoutMs for work when nothing is queued.
     *
     * @return int number of executed callbacks
     */
    public static function poll(int $timeoutMs = 0): int
    {
        $ffi = self::optional('gg_poll', 'int32_t gg_poll(int32_t timeout_ms, int32_t* processed_count);');
        if ($ffi === null) {
            throw new RuntimeException('The loaded Graftcode Gateway library does not support gg_poll().');
        }

        $processed = $ffi->new('int32_t');
        self::$nativeWaitDepth++;
        try {
            $status = (int) $ffi->gg_poll($timeoutMs, FFI::addr($processed));
        } finally {
            self::$nativeWaitDepth--;
        }
        if ($status !== self::GG_STATUS_OK) {
            throw new RuntimeException(self::lastError());
        }
        return (int) $processed->cdata;
    }

    public static function isRunning(): bool
    {
        $ffi = self::optional('gg_is_running', 'int32_t gg_is_running(int32_t* running);');
        if ($ffi === null) {
            throw new RuntimeException('The loaded Graftcode Gateway library does not support gg_is_running().');
        }

        $running = $ffi->new('int32_t');
        $status = (int) $ffi->gg_is_running(FFI::addr($running));
        if ($status !== self::GG_STATUS_OK) {
            throw new RuntimeException(self::lastError());
        }
        return (int) $running->cdata !== 0;
    }

    /**
     * Handles one MCP JSON-RPC request through gg_mcp_handle() (GG started with --singleRequest).
     * The status is the HTTP status: 200, 202, 403, 404 (GG started with --mcp=0) or 500.
     *
     * @return array{status: int, body: string, sessionId: string, protocolVersion: string}
     */
    public static function mcpHandle(string $body, string $sessionId = ''): array
    {
        // In DIRECT mode GG calls PHP from its own worker thread while this call waits. Thread-safe PHP (ZTS)
        // can run that callback; non-thread-safe PHP cannot, and the process would be killed.
        if (!PHP_ZTS && self::$dispatchMode !== self::GG_CALLBACK_DISPATCH_QUEUED) {
            throw new RuntimeException(
                'handleMcp() on non-thread-safe PHP needs GG started in poll mode (GraftcodeGateway::startPolling()); '
                . 'with start() GG would call PHP from a foreign thread, which PHP cannot do.'
            );
        }

        $ffi = self::optional('gg_mcp_handle', self::MCP_CDEF);
        if ($ffi === null) {
            throw new RuntimeException('The loaded Graftcode Gateway library does not support gg_mcp_handle().');
        }

        $response = $ffi->new('gg_mcp_response');
        // The body goes in with its length, so NUL bytes in it are kept.
        self::$nativeWaitDepth++;
        try {
            $status = (int) $ffi->gg_mcp_handle($body, strlen($body), $sessionId, FFI::addr($response));
        } finally {
            self::$nativeWaitDepth--;
        }
        if ($status !== self::GG_STATUS_OK) {
            throw new RuntimeException(self::lastError());
        }

        try {
            return [
                'status' => (int) $response->status,
                'body' => self::readBuffer($response->body),
                'sessionId' => self::readBuffer($response->session_id),
                'protocolVersion' => self::readBuffer($response->protocol_version),
            ];
        } finally {
            $ffi->gg_mcp_response_free(FFI::addr($response));
        }
    }

    public static function start(string $argsJsonUtf8): int
    {
        $status = (int) self::load()->gg_start($argsJsonUtf8);
        if ($status === self::GG_STATUS_OK) {
            self::$running = true;
            self::$stopRequested = false;
            if (!self::$shutdownRegistered) {
                // A script that ends (also after an unhandled exception or exit()) with GG still running would
                // crash at exit in DIRECT mode and hang in QUEUED mode: GG is stopped and awaited first.
                register_shutdown_function([self::class, 'shutdown']);
                self::$shutdownRegistered = true;
            }
        }
        return $status;
    }

    public static function stop(): int
    {
        $status = (int) self::load()->gg_stop();
        if ($status === self::GG_STATUS_OK) {
            self::$stopRequested = true;
        }
        return $status;
    }

    public static function waitForExit(): array
    {
        $exitCode = self::load()->new('int32_t');
        self::$nativeWaitDepth++;
        try {
            $status = (int) self::load()->gg_wait(FFI::addr($exitCode));
        } finally {
            self::$nativeWaitDepth--;
        }
        self::$running = false;
        return ['status' => $status, 'exitCode' => (int) $exitCode->cdata];
    }

    /**
     * Registered by start(); runs when the script ends. Stops GG unless the script already did and waits for it
     * (in QUEUED mode gg_wait() executes the callbacks GG still needs on this thread). Does nothing after
     * waitForExit(). Inside gg_wait()/gg_poll()/gg_mcp_handle() (exit() from a callback) it can only stop GG.
     *
     * @internal
     */
    public static function shutdown(): void
    {
        if (!self::$running || self::$ffi === null) {
            return;
        }
        try {
            if (!self::$stopRequested) {
                self::stop();
            }
            if (self::$nativeWaitDepth === 0) {
                self::waitForExit();
            }
        } catch (Throwable $ignored) {
            // Nothing can be reported at exit.
        }
    }

    public static function lastError(): string
    {
        $message = self::load()->gg_last_error();
        return $message !== null ? (string) $message : '';
    }

    private const CDEF = <<<'CDEF'
        typedef struct {
            uint8_t* data;
            size_t len;
        } gg_byte_buffer;

        typedef int32_t gg_status;
        typedef gg_status (*gg_send_command_callback)(
            gg_byte_buffer request,
            gg_byte_buffer* response_out,
            void* user_data
        );

        gg_status gg_start(const char* args_json_utf8);
        gg_status gg_stop(void);
        gg_status gg_wait(int32_t* exit_code);
        gg_status gg_set_send_command_callback(gg_send_command_callback callback, void* user_data);
        const char* gg_last_error(void);
    CDEF;

    private const MCP_CDEF = <<<'CDEF'
        typedef struct {
            uint8_t* data;
            size_t len;
        } gg_byte_buffer;

        typedef struct {
            int32_t status;
            gg_byte_buffer body;
            gg_byte_buffer session_id;
            gg_byte_buffer protocol_version;
        } gg_mcp_response;

        /* body is const uint8_t* in gg_api.h; const char* (same ABI) lets PHP pass the string without a copy. */
        int32_t gg_mcp_handle(const char* body, size_t body_len, const char* session_id_utf8, gg_mcp_response* response_out);
        void gg_mcp_response_free(gg_mcp_response* response);
    CDEF;

    private static function load(): FFI
    {
        if (self::$ffi !== null) {
            return self::$ffi;
        }

        $relativePath = self::nativeLibraryRelativePath();
        try {
            $libraryPath = self::extractNativeLibrary($relativePath);
            self::$ffi = FFI::cdef(self::CDEF, $libraryPath);
            self::$libraryPath = $libraryPath;
        } catch (Throwable $error) {
            if ($relativePath !== 'Linux/X64/lib/libgraftcode_gateway_api.so') {
                throw $error;
            }

            // RHEL 9 build first, then the EL8 build (glibc 2.28) for older distributions.
            $message = $error->getMessage();
            foreach (['rhel-9-x64', 'rhel-8-x64'] as $fallback) {
                try {
                    $libraryPath = self::extractNativeLibrary($fallback . '/lib/libgraftcode_gateway_api.so');
                    self::$ffi = FFI::cdef(self::CDEF, $libraryPath);
                    self::$libraryPath = $libraryPath;
                    break;
                } catch (Throwable $fallbackError) {
                    $message .= "; {$fallback} fallback failed: " . $fallbackError->getMessage();
                }
            }
            if (self::$ffi === null) {
                throw new RuntimeException($message, 0, $error);
            }
        }

        self::checkApiVersion((string) self::$libraryPath);
        return self::$ffi;
    }

    /**
     * Refuses a library built for another C API version (gg_api_version(), GG_API_VERSION in gg_api.h).
     */
    private static function checkApiVersion(string $libraryPath): void
    {
        try {
            $version = (int) FFI::cdef('int32_t gg_api_version(void);', $libraryPath)->gg_api_version();
        } catch (Throwable $ignored) {
            self::$ffi = null;
            throw new RuntimeException(
                'The loaded Graftcode Gateway library is older than C API version ' . self::GG_API_VERSION
                . ' (it does not export gg_api_version()); this SDK needs version ' . self::GG_API_VERSION . '.'
            );
        }
        if ($version !== self::GG_API_VERSION) {
            self::$ffi = null;
            throw new RuntimeException(
                "The loaded Graftcode Gateway library has C API version {$version}; this SDK needs version "
                . self::GG_API_VERSION . '.'
            );
        }
    }

    /**
     * Binds an optional GG function that older builds (<= 1.4.12) do not export.
     */
    private static function optional(string $name, string $declaration): ?FFI
    {
        if (array_key_exists($name, self::$optional)) {
            return self::$optional[$name];
        }

        self::load();
        try {
            self::$optional[$name] = FFI::cdef($declaration, self::$libraryPath);
        } catch (Throwable $ignored) {
            self::$optional[$name] = null;
        }
        return self::$optional[$name];
    }

    private static function reportCallbackError(Throwable $error): void
    {
        $message = get_class($error) . ': ' . $error->getMessage();
        fwrite(STDERR, '[graftcode-gateway-sdk] send-command callback failed: ' . $error . PHP_EOL);

        $ffi = self::optional('gg_set_callback_error', 'int32_t gg_set_callback_error(const char* message);');
        if ($ffi !== null) {
            try {
                $ffi->gg_set_callback_error($message);
            } catch (Throwable $ignored) {
                // Best effort only.
            }
        }
    }

    private static function nativeLibraryRelativePath(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $osDir = 'Windows';
            $libraryName = 'graftcode_gateway_api.dll';
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $osDir = 'MacOs';
            $libraryName = 'libgraftcode_gateway_api.dylib';
        } elseif (PHP_OS_FAMILY === 'Linux') {
            $osDir = 'Linux';
            $libraryName = 'libgraftcode_gateway_api.so';
        } else {
            throw new RuntimeException('Unsupported operating system: ' . PHP_OS_FAMILY . ' (expected windows/linux/macos)');
        }

        $machine = strtolower(php_uname('m'));
        if (in_array($machine, ['x86_64', 'amd64', 'x64'], true)) {
            $archDir = 'X64';
        } elseif (in_array($machine, ['aarch64', 'arm64'], true)) {
            $archDir = 'ARM64';
        } else {
            throw new RuntimeException('Unsupported architecture: ' . $machine . ' (expected x64/arm64)');
        }

        return $osDir . '/' . $archDir . '/lib/' . $libraryName;
    }

    private static function extractNativeLibrary(string $relativePath): string
    {
        $sourcePath = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'native' . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_file($sourcePath)) {
            throw new RuntimeException("Missing native library: {$sourcePath}");
        }

        // One copy per library build, named by its SHA-256 and reused by later processes, so short-lived
        // processes (one MCP request each) do not copy the library every time.
        $hash = hash_file('sha256', $sourcePath);
        if ($hash === false) {
            throw new RuntimeException("Failed to read native library: {$sourcePath}");
        }
        $targetDirectory = self::nativeCopyDirectory() . DIRECTORY_SEPARATOR . substr($hash, 0, 16);
        if (!is_dir($targetDirectory) && !@mkdir($targetDirectory, 0700) && !is_dir($targetDirectory)) {
            throw new RuntimeException("Failed to create directory: {$targetDirectory}");
        }
        $targetPath = $targetDirectory . DIRECTORY_SEPARATOR . basename($relativePath);
        // A copy is loaded only when its content is the packaged library.
        if (is_file($targetPath) && hash_file('sha256', $targetPath) === $hash) {
            return $targetPath;
        }

        // Copy under a unique name and rename it, so a concurrent process never loads a partial file.
        $partialPath = $targetPath . '.' . bin2hex(random_bytes(8)) . '.tmp';
        if (!copy($sourcePath, $partialPath)) {
            throw new RuntimeException("Failed to copy native library: {$sourcePath}");
        }
        if (!@rename($partialPath, $targetPath)) {
            // Windows cannot replace a library another process has loaded.
            @unlink($partialPath);
        }
        clearstatcache(true, $targetPath);
        if (!is_file($targetPath) || hash_file('sha256', $targetPath) !== $hash) {
            throw new RuntimeException("Native library copy does not match the packaged library: {$targetPath}");
        }
        return $targetPath;
    }

    /**
     * Per-user folder for the native library copies, in GRAFTCODE_GATEWAY_NATIVE_DIR or the system temp folder.
     * Hosts often mount /tmp noexec, and loading the copy from there fails with "failed to map segment from
     * shared object"; GRAFTCODE_GATEWAY_NATIVE_DIR moves the copies elsewhere.
     * Off Windows the folder must be a real directory owned by the current user and not writable by group or
     * others, so another user of a shared host cannot plant a library in it.
     */
    private static function nativeCopyDirectory(): string
    {
        $baseDirectory = (string) getenv('GRAFTCODE_GATEWAY_NATIVE_DIR');
        if ($baseDirectory === '') {
            $baseDirectory = sys_get_temp_dir();
        }
        $baseDirectory = rtrim($baseDirectory, '/\\');
        if (!is_dir($baseDirectory) && !@mkdir($baseDirectory, 0777, true) && !is_dir($baseDirectory)) {
            throw new RuntimeException("Failed to create directory: {$baseDirectory}");
        }

        if (PHP_OS_FAMILY === 'Windows') {
            // %TEMP% is per user on Windows; the user name only keeps users apart in a shared folder.
            $user = (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) getenv('USERNAME'));
            $directory = $baseDirectory . DIRECTORY_SEPARATOR . 'graftcode-gateway-api-' . $user;
            if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
                throw new RuntimeException("Failed to create directory: {$directory}");
            }
            return $directory;
        }

        $uid = self::currentUid($baseDirectory);
        $directory = $baseDirectory . '/graftcode-gateway-api-' . $uid;
        if (!@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException("Failed to create directory: {$directory}");
        }
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if ($stat === false
            || ($stat['mode'] & 0170000) !== 0040000
            || $stat['uid'] !== $uid
            || ($stat['mode'] & 0022) !== 0) {
            throw new RuntimeException(
                "Unsafe native library folder: {$directory}. It must be a directory owned by the current user "
                . 'and not writable by group or others.'
            );
        }
        return $directory;
    }

    private static function currentUid(string $directory): int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        // Without the posix extension: the owner of a file this process creates.
        $probe = @tempnam($directory, 'graftcode-gateway-uid-');
        if ($probe === false) {
            throw new RuntimeException("Failed to create a file in {$directory}");
        }
        $uid = @fileowner($probe);
        @unlink($probe);
        if ($uid === false) {
            throw new RuntimeException("Failed to read the owner of a file in {$directory}");
        }
        return $uid;
    }

    /**
     * @return string
     */
    private static function readBuffer($buffer): string
    {
        $size = (int) $buffer->len;
        if ($size <= 0 || $buffer->data === null) {
            return '';
        }

        return FFI::string($buffer->data, $size);
    }

    /**
     * @param string $bytes
     */
    private static function writeBuffer($responseOut, string $bytes): void
    {
        if ($responseOut === null) {
            throw new RuntimeException('response_out cannot be null');
        }

        $length = strlen($bytes);
        if ($length === 0) {
            $responseOut->data = null;
            $responseOut->len = 0;
            throw new RuntimeException('send-command handler returned an empty response');
        }

        // GG takes ownership of the buffer and releases it with the C runtime free().
        // FFI::new memory must be released with FFI::free, so allocate with malloc.
        $pointer = self::cRuntime()->malloc($length);
        if (FFI::isNull($pointer)) {
            throw new RuntimeException("malloc({$length}) failed for send-command response");
        }

        $ffi = self::load();
        $bytesPointer = $ffi->cast('uint8_t*', $pointer);
        FFI::memcpy($bytesPointer, $bytes, $length);
        $responseOut->data = $bytesPointer;
        $responseOut->len = $length;
    }

    private static function cRuntime(): FFI
    {
        if (self::$cRuntime !== null) {
            return self::$cRuntime;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $library = 'ucrtbase.dll';
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            $library = 'libSystem.dylib';
        } else {
            $library = 'libc.so.6';
        }

        self::$cRuntime = FFI::cdef('void* malloc(size_t size);', $library);
        return self::$cRuntime;
    }
}
