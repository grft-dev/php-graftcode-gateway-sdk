<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils;

use GraftCodeLogger\Logger\LoggerInterface;
use Throwable;

/** GMA logging helpers that honor {@see AnalysisLoggingScope}. */
final class GraftCodeLoggerGma
{
    private function __construct()
    {}

    /**
     * @param array<string, scalar|null> $context
     */
    public static function trackInfo(LoggerInterface $logger, string $message, array $context = []): void
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return;
        }

        $logger->trackInfo($message, $context);
    }

    /**
     * @param array<string, scalar|null> $context
     */
    public static function trackException(LoggerInterface $logger, Throwable $exception, array $context = []): void
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return;
        }

        $logger->trackException($exception, $context);
    }
}