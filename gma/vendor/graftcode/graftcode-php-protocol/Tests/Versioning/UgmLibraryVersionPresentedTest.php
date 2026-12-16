<?php

declare(strict_types=1);

namespace Tests\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\UgmLibraryVersion;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
final class UgmLibraryVersionPresentedTest extends TestCase
{
    public function testToPresentedEcosystemVersionNuGetCallerDoesNotThrow(): void
    {
        $presented = UgmLibraryVersion::toPresentedEcosystemVersion(
            '1.2.3+0',
            PackageManager::NUGET,
            PackageManager::COMPOSER
        );

        self::assertNotSame('', $presented);
    }
}