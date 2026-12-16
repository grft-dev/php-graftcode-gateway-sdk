<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning\Converters;

/**
 * Canonical on-wire SemVer 2.0 — delegates to NuGet rules.
 */
final readonly class CanonicalVersionConverter implements IVersionConverter
{
    private NuGetVersionConverter $inner;

    public function __construct()
    {
        $this->inner = new NuGetVersionConverter();
    }

    public function toCanonical(string $versionString): \GraftcodeProtocol\Models\PackageVersion
    {
        return $this->inner->toCanonical($versionString);
    }

    public function tryToCanonical(string $versionString): \GraftcodeProtocol\Versioning\ParseResult
    {
        return $this->inner->tryToCanonical($versionString);
    }

    public function fromCanonical(?\GraftcodeProtocol\Models\PackageVersion $canonical): string
    {
        return $this->inner->fromCanonical($canonical);
    }

    public function tryFromCanonical(?\GraftcodeProtocol\Models\PackageVersion $canonical): array
    {
        return $this->inner->tryFromCanonical($canonical);
    }
}