<?php

declare(strict_types=1);

namespace Tests\Versioning;

use GraftcodeProtocol\Enums\PackageManager;
use GraftcodeProtocol\Versioning\UgmLibraryVersion;
use PHPUnit\Framework\TestCase;

final class VersionConversionMatrixTest extends TestCase
{
    private const HOSTED = ['Maven', 'NuGet', 'Npm', 'Python', 'RubyGems', 'Composer'];

    public static function hostedPairs(): array
    {
        $pairs = [];
        foreach (self::HOSTED as $source) {
            foreach (self::HOSTED as $target) {
                $pairs[] = [$source, $target];
            }
        }

        return $pairs;
    }

    /**
     * @dataProvider hostedPairs
     */
    public function testEverySourceToTargetPairUsesCommittedSamples(string $source, string $target): void
    {
        $samplesPath = $this->findGoldenDir() . '/ecosystem-version-samples.json';
        $samples = json_decode((string) file_get_contents($samplesPath), true, 512, JSON_THROW_ON_ERROR)['samples'];
        $sourcePm = $this->parsePackageManager($source);
        $targetPm = $this->parsePackageManager($target);
        $rows = array_filter($samples, static fn (array $row): bool => $row['source'] === $source);
        self::assertNotEmpty($rows, "no samples for {$source}");
        foreach ($rows as $row) {
            $canonical = UgmLibraryVersion::canonicalizeFromSource($row['raw'], $sourcePm);
            $ecosystem = UgmLibraryVersion::toEcosystemVersion($canonical, $targetPm);
            self::assertNotSame('', trim($ecosystem));
        }
    }

    public function testFullSourceToTargetMatrixMatchesCrossRuntimeContract(): void
    {
        $goldenPath = $this->findGoldenPath();
        self::assertFileExists($goldenPath);
        $payload = json_decode((string) file_get_contents($goldenPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $payload['SchemaVersion']);

        foreach ($payload['Cases'] as $case) {
            $source = $this->parsePackageManager($case['Source']);
            $target = $this->parsePackageManager($case['Target']);
            $canonical = UgmLibraryVersion::canonicalizeFromSource($case['Raw'], $source);
            self::assertSame($case['Canonical'], $canonical);
            $ecosystem = UgmLibraryVersion::toEcosystemVersion($canonical, $target);
            self::assertSame($case['Ecosystem'], $ecosystem);
            $roundTrip = null;
            try {
                $roundTrip = UgmLibraryVersion::canonicalizeFromSource($ecosystem, $target);
            } catch (\InvalidArgumentException) {
            }
            self::assertSame($case['RoundTripCanonical'], $roundTrip);
        }
    }

    private function findGoldenPath(): string
    {
        return $this->findGoldenDir() . '/version-conversion-matrix.json';
    }

    private function findGoldenDir(): string
    {
        $dir = __DIR__;
        for ($i = 0; $i < 12; $i++) {
            $marker = $dir . '/../../../../../cross-runtime-golden/ecosystem-version-samples.json';
            if (is_file($marker)) {
                return $dir . '/../../../../../cross-runtime-golden';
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