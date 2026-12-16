<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Tests\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\Converters\CanonicalVersionConverter;
use GraftcodeProtocol\Versioning\Converters\ComposerVersionConverter;
use GraftcodeProtocol\Versioning\Converters\MavenVersionConverter;
use GraftcodeProtocol\Versioning\Converters\NpmVersionConverter;
use GraftcodeProtocol\Versioning\Converters\NuGetVersionConverter;
use GraftcodeProtocol\Versioning\Converters\PythonVersionConverter;
use GraftcodeProtocol\Versioning\Converters\RubyGemsVersionConverter;
use GraftcodeProtocol\Versioning\VersionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionConverterRegistryTest extends TestCase
{
    /**
     * @return iterable<string, array{PackageManager, class-string}>
     */
    public static function converterTypesProvider(): iterable
    {
        yield 'nuget' => [PackageManager::NUGET, NuGetVersionConverter::class];
        yield 'python' => [PackageManager::PYTHON, PythonVersionConverter::class];
        yield 'npm' => [PackageManager::NPM, NpmVersionConverter::class];
        yield 'maven' => [PackageManager::MAVEN, MavenVersionConverter::class];
        yield 'rubygems' => [PackageManager::RUBYGEMS, RubyGemsVersionConverter::class];
        yield 'composer' => [PackageManager::COMPOSER, ComposerVersionConverter::class];
        yield 'canonical' => [PackageManager::CANONICAL, CanonicalVersionConverter::class];
    }

    #[DataProvider('converterTypesProvider')]
    public function testGetConverterReturnsExpectedType(PackageManager $pm, string $expectedClass): void
    {
        self::assertInstanceOf($expectedClass, VersionConverter::getConverter($pm));
    }

    public function testPackageManagerCasesCount(): void
    {
        self::assertCount(7, PackageManager::cases());
    }
}