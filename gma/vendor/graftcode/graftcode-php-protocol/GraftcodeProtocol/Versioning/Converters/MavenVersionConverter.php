<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning\Converters;

use Exception;
use GraftcodeProtocol\Models\PackageVersion;
use GraftcodeProtocol\Versioning\ParseResult;
use InvalidArgumentException;

/**
 * Converts between Maven version strings and the canonical PackageVersion format.
 */
final readonly class MavenVersionConverter implements IVersionConverter
{
    private const string SNAPSHOT_LABEL = 'SNAPSHOT';
    private const string MAVEN_VERSION_REGEX = '/^(?<major>\d+)(?:\.(?<minor>\d+))?(?:\.(?<patch>\d+))?(?:-(?<prerelease>[A-Za-z0-9][A-Za-z0-9.-]*))?$/i';
    private const string TIMESTAMP_PATTERN = '/^\d{8}\.\d{6}-\d+$/';

    public function toCanonical(string $versionString): PackageVersion
    {
        $result = $this->tryToCanonical($versionString);
        if (!$result->success) {
            throw new InvalidArgumentException("Invalid Maven version format: '{$versionString}'");
        }

        return $result->packageVersion;
    }

    public function tryToCanonical(string $versionString): ParseResult
    {
        if (trim($versionString) === '') {
            return ParseResult::failureResult('Version string cannot be null or empty.');
        }

        if (!preg_match(self::MAVEN_VERSION_REGEX, trim($versionString), $matches)) {
            return ParseResult::failureResult("Invalid Maven version format: '{$versionString}'");
        }

        $major = (int) $matches['major'];
        $minor = isset($matches['minor']) && $matches['minor'] !== '' ? (int) $matches['minor'] : 0;
        $patch = isset($matches['patch']) && $matches['patch'] !== '' ? (int) $matches['patch'] : 0;

        $prereleaseLabel = null;
        $prereleaseNumber = null;
        $buildMetadata = null;

        if (isset($matches['prerelease']) && $matches['prerelease'] !== '') {
            $qualifier = $matches['prerelease'];

            if (preg_match(self::TIMESTAMP_PATTERN, $qualifier)) {
                $prereleaseLabel = 'snapshot';
                $buildMetadata = $qualifier;
            } elseif (strcasecmp($qualifier, self::SNAPSHOT_LABEL) === 0) {
                $prereleaseLabel = 'snapshot';
            } else {
                $parts = explode('-', $qualifier);
                $prereleaseLabel = strtolower($parts[0]);

                for ($i = 1; $i < count($parts); $i++) {
                    $part = $parts[$i];
                    if (is_numeric($part) && $prereleaseNumber === null) {
                        $prereleaseNumber = (int) $part;
                    } elseif (strcasecmp($part, self::SNAPSHOT_LABEL) === 0) {
                        $buildMetadata = $buildMetadata === null ? 'snapshot' : $buildMetadata . '.snapshot';
                    } elseif ($prereleaseNumber === null && !is_numeric($part)) {
                        $prereleaseLabel .= '.' . strtolower($part);
                    }
                }

                if ($prereleaseNumber === null && str_contains($prereleaseLabel, '.')) {
                    $dotParts = explode('.', $prereleaseLabel);
                    $last = array_pop($dotParts);
                    if (is_numeric($last)) {
                        $prereleaseLabel = implode('.', $dotParts);
                        $prereleaseNumber = (int) $last;
                    }
                }
            }
        }

        return ParseResult::successResult(
            new PackageVersion($major, $minor, $patch, $prereleaseLabel, $prereleaseNumber, $buildMetadata)
        );
    }

    public function fromCanonical(?PackageVersion $canonical): string
    {
        if ($canonical === null) {
            throw new InvalidArgumentException('Canonical version cannot be null.');
        }

        $version = $canonical->major . '.' . $canonical->minor . '.' . $canonical->patch;

        if ($canonical->prereleaseLabel !== null) {
            $mavenLabel = strtolower($canonical->prereleaseLabel);

            if ($mavenLabel === 'snapshot'
                && $canonical->buildMetadata !== null
                && preg_match(self::TIMESTAMP_PATTERN, $canonical->buildMetadata)) {
                $version .= '-' . $canonical->buildMetadata;
            } else {
                $version .= '-' . str_replace('.', '-', $mavenLabel);
                if ($canonical->prereleaseNumber !== null) {
                    $version .= '-' . $canonical->prereleaseNumber;
                }
                if ($canonical->buildMetadata !== null
                    && stripos($canonical->buildMetadata, 'snapshot') !== false) {
                    $version .= '-SNAPSHOT';
                }
            }
        }

        return $version;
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