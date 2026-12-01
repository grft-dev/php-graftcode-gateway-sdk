<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils\Logger;

use GraftCodeLogger\Logger\LoggerInterface;
use GraftCodeLogger\Logger\Scope\OperationScope;
use GraftcodeModuleAnalyzer\Utils\AnalysisLoggingScope;
use Throwable;

/**
 * Forwards logger calls unless a local analysis scope has logging disabled.
 */
final readonly class ScopedLogger implements LoggerInterface
{
    public function __construct(private LoggerInterface $inner)
    {}

    public function trackEvent(string $name, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackEvent($name, $properties);
    }

    public function trackException(Throwable $exception, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackException($exception, $properties);
    }

    public function trackMetric(string $name, float|int|string $value, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackMetric($name, $value, $properties);
    }

    public function trackRequest(
        string $name,
        string $url,
        float|int|string $duration,
        bool $success,
        string $responseCode,
        array $properties = [],
    ): null {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackRequest($name, $url, $duration, $success, $responseCode, $properties);
    }

    public function trackInfo(string $message, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackInfo($message, $properties);
    }

    public function trackVerbose(string $message, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackVerbose($message, $properties);
    }

    public function trackWarning(string $message, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackWarning($message, $properties);
    }

    public function trackError(string $message, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackError($message, $properties);
    }

    public function trackCritical(string $message, array $properties = []): null
    {
        if (AnalysisLoggingScope::isSuppressed()) {
            return null;
        }

        return $this->inner->trackCritical($message, $properties);
    }

    public function startOperation(
        ?string $traceId = null,
        ?string $parentSpanId = null,
        ?string $methodName = null,
        ?string $url = null,
    ): OperationScope {
        return $this->inner->startOperation($traceId, $parentSpanId, $methodName, $url);
    }

    public function getTraceId(): string
    {
        return $this->inner->getTraceId();
    }
}
