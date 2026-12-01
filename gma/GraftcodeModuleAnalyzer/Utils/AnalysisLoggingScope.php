<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils;

/**
 * Request-scoped flag to suppress GMA telemetry during AnalyzeLocal.
 */
final class AnalysisLoggingScope
{
    private static int $suppressDepth = 0;

    public static function isSuppressed(): bool
    {
        return self::$suppressDepth > 0;
    }

    public static function enterSuppress(): AnalysisLoggingSuppressToken
    {
        self::$suppressDepth++;

        return new AnalysisLoggingSuppressToken();
    }

    public static function exitSuppress(): void
    {
        if (self::$suppressDepth > 0) {
            self::$suppressDepth--;
        }
    }
}

final class AnalysisLoggingSuppressToken
{
    private bool $disposed = false;

    public function __destruct()
    {
        $this->dispose();
    }

    public function dispose(): void
    {
        if ($this->disposed) {
            return;
        }

        $this->disposed = true;
        AnalysisLoggingScope::exitSuppress();
    }
}