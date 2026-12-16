<?php

declare(strict_types=1);

namespace Tests\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\UgmLibraryVersion;
use PHPUnit\Framework\TestCase;

final class UgmBlobPathLookupGoldenTest extends TestCase
{
    public function testMatchesDotNetGoldenMatrix(): void
    {
        $goldenPath = $this->findGoldenPath();
        self::assertFileExists($goldenPath, 'Missing ugm-blob-lookup-matrix.json');
        $payload = json_decode((string) file_get_contents($goldenPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['SchemaVersion']);
        foreach ($payload['Cases'] as $case) {
            $hosted = $this->parsePackageManager($case['Hosted']);
            $resolveAs = $case['ResolveAs'] === null
                ? null
                : $this->parsePackageManager($case['ResolveAs']);
            $actual = UgmLibraryVersion::getUgmBlobPathLookupCandidates($case['Raw'], $hosted, $resolveAs);
            self::assertSame(
                $case['Candidates'],
                $actual,
                sprintf('Mismatch for case %s', $case['Id'] ?? ''),
            );
        }
    }

    private function findGoldenPath(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 12; $i++) {
            $marker = $dir . '/../../../../../cross-runtime-golden/ecosystem-version-samples.json';
            if (is_file($marker)) {
                return $dir . '/../../../../../cross-runtime-golden/ugm-blob-lookup-matrix.json';
            }
            $dir = dirname($dir);
        }

        throw new \RuntimeException('cross-runtime-golden not found');
    }

    private function parsePackageManager(string $name): PackageManager
    {
        $key = strtoupper(preg_replace('/[^a-zA-Z]/', '', $name) ?? '');
        return constant(PackageManager::class . '::' . $key);
    }
}