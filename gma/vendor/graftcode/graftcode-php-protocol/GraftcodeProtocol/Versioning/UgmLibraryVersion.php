<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use InvalidArgumentException;

/**
 * LIBRARY payload index 2 is canonical on the wire; convert at GMA and back at GCG/GPMG.
 */
final class UgmLibraryVersion
{
    private function __construct()
    {
    }

    public static function canonicalizeFromSource(string $rawVersion, PackageManager $sourcePackageManager): string
    {
        if (trim($rawVersion) === '') {
            throw new InvalidArgumentException('Version is empty');
        }

        $trimmed = trim($rawVersion);

        if ($sourcePackageManager !== PackageManager::CANONICAL) {
            $fromEcosystem = VersionConverter::tryToCanonical($trimmed, $sourcePackageManager);
            if ($fromEcosystem->success && $fromEcosystem->packageVersion !== null) {
                return VersionConverter::toCanonicalString($fromEcosystem->packageVersion);
            }
        }

        $existing = VersionConverter::tryFromCanonicalString($trimmed);
        if ($existing->success && $existing->packageVersion !== null) {
            return VersionConverter::toCanonicalString($existing->packageVersion);
        }

        $converted = VersionConverter::tryToCanonical($trimmed, $sourcePackageManager);
        if (!$converted->success || $converted->packageVersion === null) {
            throw new InvalidArgumentException("Invalid version '{$rawVersion}' for {$sourcePackageManager->value}");
        }

        return VersionConverter::toCanonicalString($converted->packageVersion);
    }

    public static function canonicalFromUgmPayload(string $payloadVersion, PackageManager $fallbackSource): string
    {
        if (trim($payloadVersion) === '') {
            throw new InvalidArgumentException('Version is empty');
        }

        $trimmed = trim($payloadVersion);

        if ($fallbackSource !== PackageManager::CANONICAL) {
            $fromFallback = VersionConverter::tryToCanonical($trimmed, $fallbackSource);
            if ($fromFallback->success && $fromFallback->packageVersion !== null) {
                return VersionConverter::toCanonicalString($fromFallback->packageVersion);
            }
        }

        $wire = VersionConverter::tryFromCanonicalString($trimmed);
        if ($wire->success && $wire->packageVersion !== null) {
            return VersionConverter::toCanonicalString($wire->packageVersion);
        }

        return self::canonicalizeFromSource($trimmed, $fallbackSource);
    }

    public static function toEcosystemVersion(string $canonicalOnWire, PackageManager $targetPackageManager): string
    {
        return VersionConverter::fromCanonical(
            VersionConverter::fromCanonicalString($canonicalOnWire),
            $targetPackageManager
        );
    }

    public static function toPresentedEcosystemVersion(
        string $canonicalOnWire,
        PackageManager $hostedPackageManager,
        PackageManager $targetPackageManager
    ): string {
        $presented = null;
        if (self::tryPresentNuGetStableRevisionForCaller(
            $canonicalOnWire,
            $hostedPackageManager,
            $targetPackageManager,
            $presented
        )) {
            return $presented;
        }

        return self::toEcosystemVersion($canonicalOnWire, $targetPackageManager);
    }

    private static function tryPresentNuGetStableRevisionForCaller(
        string $canonicalOnWire,
        PackageManager $hostedPackageManager,
        PackageManager $callerPackageManager,
        ?string &$presented
    ): bool {
        $presented = null;
        if ($hostedPackageManager !== PackageManager::NUGET && $callerPackageManager !== PackageManager::NUGET) {
            return false;
        }

        $parsed = VersionConverter::fromCanonicalString(trim($canonicalOnWire));
        if ($parsed->prereleaseLabel !== null && $parsed->prereleaseLabel !== '') {
            return false;
        }

        if ($parsed->buildMetadata !== null && $parsed->buildMetadata !== '') {
            if (!ctype_digit($parsed->buildMetadata) || (int) $parsed->buildMetadata !== 0) {
                return false;
            }
        }

        try {
            $core = "{$parsed->major}.{$parsed->minor}.{$parsed->patch}";
            $canonicalCore = self::canonicalizeFromSource($core, PackageManager::NUGET);
            $presented = self::toEcosystemVersion($canonicalCore, $callerPackageManager);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    public static function toUgmBlobPathVersion(string $payloadVersion, PackageManager $hostedFallback): string
    {
        return self::canonicalFromUgmPayload($payloadVersion, $hostedFallback);
    }

    public static function toUgmBlobPathVersionFromRuntimeLabel(string $payloadVersion, ?string $hostedRuntimeLabel): string
    {
        return self::toUgmBlobPathVersion($payloadVersion, HostedRuntimePackageManager::fromRuntimeLabel($hostedRuntimeLabel));
    }

    public static function toLegacyUgmBlobPathVersion(string $version): string
    {
        if (trim($version) === '') {
            return '';
        }

        $trimmed = trim($version);
        $metaPlus = strpos($trimmed, '+');
        $metaHyphen = strpos($trimmed, '-');
        $meta = -1;
        if ($metaPlus !== false && $metaHyphen !== false) {
            $meta = min($metaPlus, $metaHyphen);
        } elseif ($metaPlus !== false) {
            $meta = $metaPlus;
        } elseif ($metaHyphen !== false) {
            $meta = $metaHyphen;
        }

        $core = $meta >= 0 ? substr($trimmed, 0, $meta) : $trimmed;
        $parts = explode('.', $core);
        $slice = count($parts) > 3 ? array_slice($parts, 0, 3) : $parts;

        return implode('.', $slice);
    }

    /**
     * @return list<string>
     */
    public static function getUgmBlobPathLookupCandidates(
        string $versionOrPayload,
        PackageManager $hostedFallback,
        ?PackageManager $resolveAsPackageManager = null
    ): array {
        if (trim($versionOrPayload) === '') {
            return [];
        }

        $ordered = [];
        $seen = [];
        $add = static function (?string $value) use (&$ordered, &$seen): void {
            if ($value === null || trim($value) === '') {
                return;
            }
            $v = trim($value);
            if (isset($seen[strtolower($v)])) {
                return;
            }
            $seen[strtolower($v)] = true;
            $ordered[] = $v;
        };

        $trimmedInput = trim($versionOrPayload);

        try {
            $add(self::toUgmBlobPathVersion($trimmedInput, $hostedFallback));
        } catch (InvalidArgumentException) {
        }

        if ($resolveAsPackageManager !== null) {
            try {
                $add(self::canonicalizeFromSource($trimmedInput, $resolveAsPackageManager));
            } catch (InvalidArgumentException) {
            }
        }

        $add($trimmedInput);
        $add(self::toLegacyUgmBlobPathVersion($trimmedInput));

        try {
            $add(self::toLegacyUgmBlobPathVersion(self::canonicalFromUgmPayload($trimmedInput, $hostedFallback)));
        } catch (InvalidArgumentException) {
        }

        self::appendEcosystemBlobLookupAliases($trimmedInput, $hostedFallback, $resolveAsPackageManager, $add);

        return $ordered;
    }

    private static function shouldApplyNuGetBlobLookupAliases(
        PackageManager $hostedFallback,
        ?PackageManager $resolveAsPackageManager
    ): bool {
        return $hostedFallback === PackageManager::NUGET
            || $resolveAsPackageManager === PackageManager::NUGET;
    }

  /**
   * @param callable(?string): void $add
   */
    private static function appendNuGetStableRevisionBlobLookupAliases(string $versionOrPayload, callable $add): void
    {
        $parsedResult = VersionConverter::tryToCanonical($versionOrPayload, PackageManager::NUGET);
        if (!$parsedResult->success || !($parsedResult->packageVersion instanceof \GraftcodeProtocol\Models\PackageVersion)) {
            return;
        }
        $parsed = $parsedResult->packageVersion;
        if ($parsed->prereleaseLabel !== null && $parsed->prereleaseLabel !== '') {
            return;
        }

        $core = $parsed->major . '.' . $parsed->minor . '.' . $parsed->patch;
        $buildMetadata = $parsed->buildMetadata;
        if ($buildMetadata === null || $buildMetadata === '') {
            $add($core . '+0');
            return;
        }
        if (ctype_digit($buildMetadata) && (int) $buildMetadata === 0) {
            $add($core);
        }
    }

  /**
   * @param callable(?string): void $add
   */
    private static function appendEcosystemBlobLookupAliases(
        string $trimmedInput,
        PackageManager $hostedFallback,
        ?PackageManager $resolveAsPackageManager,
        callable $add
    ): void {
        if (!self::shouldApplyNuGetBlobLookupAliases($hostedFallback, $resolveAsPackageManager)) {
            return;
        }
        self::appendNuGetStableRevisionBlobLookupAliases($trimmedInput, $add);
    }
}