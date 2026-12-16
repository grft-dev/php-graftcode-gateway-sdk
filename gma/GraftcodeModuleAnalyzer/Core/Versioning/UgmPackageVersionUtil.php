<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Versioning;

use GraftcodeModuleAnalyzer\Utils\Exception\EmptyUgmPackageVersionException;
use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\UgmLibraryVersion;

final class UgmPackageVersionUtil
{
    public const DEFAULT_SOURCE_PACKAGE_MANAGER = PackageManager::COMPOSER;

    private function __construct()
    {
    }

    public static function canonicalizeFromSource(
        string $rawVersion,
        PackageManager $source = self::DEFAULT_SOURCE_PACKAGE_MANAGER,
    ): string {
        if (trim($rawVersion) === '') {
            throw new EmptyUgmPackageVersionException();
        }

        return UgmLibraryVersion::canonicalizeFromSource($rawVersion, $source);
    }
}