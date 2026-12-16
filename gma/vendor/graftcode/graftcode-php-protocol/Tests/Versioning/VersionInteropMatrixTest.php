<?php

declare(strict_types=1);

namespace Tests\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\UgmLibraryVersion;
use GraftcodeProtocol\Versioning\VersionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionInteropMatrixTest extends TestCase
{
    public static function ecosystemSamples(): array
    {
        return [
            [PackageManager::MAVEN, '1.0-SNAPSHOT'],
            [PackageManager::MAVEN, '1.0.0-SNAPSHOT'],
            [PackageManager::MAVEN, '1.2.3-beta.1'],
            [PackageManager::NUGET, '1.0'],
            [PackageManager::NUGET, '1.0.0.0'],
            [PackageManager::NPM, 'v1.2.3'],
            [PackageManager::PYTHON, '1.0.0+ubuntu1'],
            [PackageManager::RUBYGEMS, '1.0.0.beta.1'],
            [PackageManager::COMPOSER, '1.0.0-RC.1'],
        ];
    }

    public static function ecosystemRoundTrips(): array
    {
        return [
            [PackageManager::MAVEN, '1.0-SNAPSHOT', PackageManager::MAVEN],
            [PackageManager::NUGET, '1.0.0.0', PackageManager::NUGET],
            [PackageManager::RUBYGEMS, '1.0.0.pre.2', PackageManager::RUBYGEMS],
            [PackageManager::COMPOSER, '1.0.0-RC.1', PackageManager::COMPOSER],
        ];
    }

    #[DataProvider('ecosystemSamples')]
    public function testToCanonicalSucceeds(PackageManager $source, string $raw): void
    {
        $converted = VersionConverter::tryToCanonical($raw, $source);
        self::assertTrue($converted->success, $converted->errorMessage ?? '');
        $onWire = VersionConverter::toCanonicalString($converted->packageVersion);
        self::assertNotEmpty($onWire);
    }

    #[DataProvider('ecosystemSamples')]
    public function testUgmBlobPathFromEcosystem(PackageManager $source, string $raw): void
    {
        $converted = VersionConverter::tryToCanonical($raw, $source);
        $onWire = VersionConverter::toCanonicalString($converted->packageVersion);
        self::assertSame($onWire, UgmLibraryVersion::toUgmBlobPathVersion($onWire, PackageManager::CANONICAL));
    }

    #[DataProvider('ecosystemSamples')]
    public function testLookupCandidatesPreferCanonical(PackageManager $source, string $raw): void
    {
        $converted = VersionConverter::tryToCanonical($raw, $source);
        $onWire = VersionConverter::toCanonicalString($converted->packageVersion);
        $candidates = UgmLibraryVersion::getUgmBlobPathLookupCandidates($raw, $source);
        self::assertContains($onWire, $candidates);
        self::assertSame($onWire, $candidates[0]);
    }

    #[DataProvider('ecosystemRoundTrips')]
    public function testEcosystemRoundTrip(PackageManager $source, string $raw, PackageManager $target): void
    {
        $canonical = UgmLibraryVersion::canonicalizeFromSource($raw, $source);
        $ecosystem = UgmLibraryVersion::toEcosystemVersion($canonical, $target);
        self::assertNotEmpty($ecosystem);
        $back = UgmLibraryVersion::canonicalizeFromSource($ecosystem, $target);
        self::assertSame($canonical, $back);
    }
}