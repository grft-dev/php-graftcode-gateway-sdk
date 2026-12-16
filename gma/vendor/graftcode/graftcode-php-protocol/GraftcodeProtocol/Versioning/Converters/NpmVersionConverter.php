<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning\Converters;

/**
 * Converts between npm (Node.js) version strings and the canonical PackageVersion format.
 */
final readonly class NpmVersionConverter extends NuGetVersionConverter
{
    public function tryToCanonical(string $versionString): \GraftcodeProtocol\Versioning\ParseResult
    {
        return parent::tryToCanonical($this->normalizeVersionString($versionString));
    }

    public function toCanonical(string $versionString): \GraftcodeProtocol\Models\PackageVersion
    {
        return parent::toCanonical($this->normalizeVersionString($versionString));
    }

    private function normalizeVersionString(string $versionString): string
    {
        $trimmed = trim($versionString);

        return preg_match('/^[vV]/', $trimmed) === 1 ? substr($trimmed, 1) : $trimmed;
    }
}