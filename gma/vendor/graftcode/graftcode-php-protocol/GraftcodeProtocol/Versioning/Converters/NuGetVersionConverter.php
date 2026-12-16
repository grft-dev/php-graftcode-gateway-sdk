<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning\Converters;

use Exception;
use GraftcodeProtocol\Models\PackageVersion;
use GraftcodeProtocol\Versioning\ParseResult;
use InvalidArgumentException;

readonly class NuGetVersionConverter implements IVersionConverter
{
    private const string TWO_PART = '/^(\d+)\.(\d+)$/';
    private const string FOUR_PART = '/^(\d+)\.(\d+)\.(\d+)\.(\d+)$/';

    public function toCanonical(string $versionString): PackageVersion
    {
        $result = $this->tryToCanonical($versionString);
        if (!$result->success) {
            throw new InvalidArgumentException('Invalid NuGet version format: ' . $result->errorMessage);
        }

        return $result->packageVersion;
    }

    public function tryToCanonical(string $versionString): ParseResult
    {
        if (trim($versionString) === '') {
            return ParseResult::failureResult('Version string cannot be null or empty.');
        }

        $trimmed = trim($versionString);
        $parsed = PackageVersion::tryParse($trimmed);
        if ($parsed->success) {
            return $parsed;
        }

        if (preg_match(self::TWO_PART, $trimmed, $two)) {
            return ParseResult::successResult(new PackageVersion((int) $two[1], (int) $two[2], 0));
        }

        if (preg_match(self::FOUR_PART, $trimmed, $four)) {
            return ParseResult::successResult(new PackageVersion(
                (int) $four[1],
                (int) $four[2],
                (int) $four[3],
                null,
                null,
                $four[4]
            ));
        }

        return $parsed;
    }

    public function fromCanonical(?PackageVersion $canonical): string
    {
        if ($canonical === null) {
            throw new InvalidArgumentException('Canonical version cannot be null.');
        }

        if ($canonical->buildMetadata !== null
            && $canonical->prereleaseLabel === null
            && preg_match('/^\d+$/', $canonical->buildMetadata)) {
            return $canonical->major . '.' . $canonical->minor . '.' . $canonical->patch . '.' . $canonical->buildMetadata;
        }

        return $canonical->__toString();
    }

    public function tryFromCanonical(?PackageVersion $canonical): array
    {
        if ($canonical === null) {
            return ['success' => false, 'versionString' => null, 'errorMessage' => 'Canonical version cannot be null.'];
        }

        try {
            return ['success' => true, 'versionString' => $this->fromCanonical($canonical), 'errorMessage' => null];
        } catch (Exception $e) {
            return ['success' => false, 'versionString' => null, 'errorMessage' => $e->getMessage()];
        }
    }
}