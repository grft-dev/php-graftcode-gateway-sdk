<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils;

use GraftcodeModuleAnalyzer\Utils\Exception\Zip\{
    ZipArchiveEntryRejectedException,
    ZipArchiveExtractionException,
    ZipArchiveLimitExceededException,
    ZipFileOpenException
};
use Throwable;
use ZipArchive;

use function array_diff;
use function dirname;
use function is_dir;
use function rmdir;
use function scandir;
use function unlink;
use function explode;
use function feof;
use function fread;
use function fwrite;
use function fclose;
use function fopen;
use function is_link;
use function mkdir;
use function pathinfo;
use function realpath;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function rtrim;

/**
 * Validates and extracts ZIP archives (posture aligned with JVM InterfaceAnalyzer).
 */
final class SecureZipExtractor
{
    public const int MAX_ENTRY_UNCOMPRESSED_BYTES = 104_857_600; // 100 MiB

    public const int MAX_ARCHIVE_TOTAL_UNCOMPRESSED_BYTES = 1_073_741_824; // 1 GiB

    public const int MAX_ARCHIVE_ENTRIES = 100_000;

    public const int MAX_COMPRESSION_RATIO = 100;

    private const int STREAM_READ_CHUNK_BYTES = 1_048_576;

    public static function extractToSiblingDirectory(string $zipPath): string
    {
        $zip = new ZipArchive();
        if (true !== $zip->open($zipPath)) {
            throw new ZipFileOpenException($zipPath);
        }

        $extractPath = dirname($zipPath) . DIRECTORY_SEPARATOR . pathinfo($zipPath, PATHINFO_FILENAME);
        if (is_dir($extractPath)) {
            $zip->close();
            throw new ZipArchiveExtractionException(
                sprintf('Refusing to extract into an existing directory: %s', $extractPath),
            );
        }

        if (false === mkdir($extractPath, 0700, true)) {
            $zip->close();
            throw new ZipArchiveExtractionException(sprintf('Cannot create extract directory: %s', $extractPath));
        }

        try {
            $extractRoot = realpath($extractPath);
            if (false === $extractRoot) {
                throw new ZipArchiveExtractionException(sprintf('Cannot resolve extract root: %s', $extractPath));
            }

            $entryCount = $zip->numFiles;
            if ($entryCount > self::MAX_ARCHIVE_ENTRIES) {
                throw new ZipArchiveLimitExceededException(
                    sprintf('Too many ZIP entries (%d). Possible zip bomb attack.', $entryCount),
                );
            }

            $totalUncompressedBytes = 0;

            for ($index = 0; $index < $entryCount; ++$index) {
                $entryName = $zip->getNameIndex($index);
                if (false === $entryName) {
                    continue;
                }

                if (self::isUnsafeEntryName($entryName)) {
                    throw new ZipArchiveEntryRejectedException(
                        sprintf('Invalid ZIP entry name detected: %s', $entryName),
                    );
                }

                $isDirectoryEntry = str_ends_with(str_replace('\\', '/', $entryName), '/');

                $stat = $zip->statIndex($index);
                if (false !== $stat) {
                    self::validateEntrySize($stat);
                    self::validateCompressionRatio($stat);

                    if (false === $isDirectoryEntry) {
                        $entrySize = (int) ($stat['size'] ?? 0);
                        if (
                            $entrySize > 0
                            && ($totalUncompressedBytes + $entrySize) > self::MAX_ARCHIVE_TOTAL_UNCOMPRESSED_BYTES
                        ) {
                            throw new ZipArchiveLimitExceededException(
                                'ZIP total uncompressed size too large. Possible zip bomb attack.',
                            );
                        }
                    }
                }

                $targetPath = self::resolveSafeTargetPath($extractRoot, $entryName);
                if ($targetPath === null) {
                    throw new ZipArchiveEntryRejectedException(
                        sprintf('ZIP entry escapes extract root: %s', $entryName),
                    );
                }

                self::assertNoSymlinkInTargetPath($extractRoot, $targetPath);

                if ($isDirectoryEntry) {
                    self::ensureDirectoryExists($targetPath, $entryName, 'ZIP entry directory');
                    continue;
                }

                self::ensureDirectoryExists(dirname($targetPath), $entryName, 'ZIP entry parent directory');

                self::streamZipEntryToPath($zip, $entryName, $targetPath, $totalUncompressedBytes);
            }

            return $extractPath;
        } catch (Throwable $exception) {
            self::removeExtractDirectory($extractPath);
            throw $exception;
        } finally {
            $zip->close();
        }
    }

    private static function streamZipEntryToPath(
        ZipArchive $zip,
        string $entryName,
        string $targetPath,
        int &$totalUncompressedBytes,
    ): void {
        $stream = $zip->getStream($entryName);
        if (false === $stream) {
            throw new ZipArchiveExtractionException(
                sprintf('Cannot read ZIP entry: %s', $entryName),
            );
        }

        $output = fopen($targetPath, 'wb');
        if (false === $output) {
            fclose($stream);

            throw new ZipArchiveExtractionException(
                sprintf('Cannot open ZIP entry output: %s', $entryName),
            );
        }

        $entryBytes = 0;

        try {
            while (false === feof($stream)) {
                $chunk = fread($stream, self::STREAM_READ_CHUNK_BYTES);
                if (false === $chunk) {
                    throw new ZipArchiveExtractionException(
                        sprintf('Cannot read ZIP entry: %s', $entryName),
                    );
                }

                if ($chunk === '') {
                    break;
                }

                $chunkLength = strlen($chunk);
                $entryBytes += $chunkLength;
                if ($entryBytes > self::MAX_ENTRY_UNCOMPRESSED_BYTES) {
                    throw new ZipArchiveLimitExceededException(
                        sprintf('ZIP entry too large: %s', $entryName),
                    );
                }

                $totalUncompressedBytes += $chunkLength;
                if ($totalUncompressedBytes > self::MAX_ARCHIVE_TOTAL_UNCOMPRESSED_BYTES) {
                    throw new ZipArchiveLimitExceededException(
                        'ZIP total uncompressed size too large. Possible zip bomb attack.',
                    );
                }

                $written = fwrite($output, $chunk);
                if ($written !== $chunkLength) {
                    throw new ZipArchiveExtractionException(
                        sprintf('Cannot write ZIP entry: %s', $entryName),
                    );
                }
            }
        } finally {
            fclose($stream);
            fclose($output);
        }
    }

    private static function removeExtractDirectory(string $path): void
    {
        if (false === is_dir($path)) {
            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $child = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($child) ? self::removeExtractDirectory($child) : unlink($child);
        }

        rmdir($path);
    }

    private static function ensureDirectoryExists(string $path, string $entryName, string $context): void
    {
        if (is_dir($path)) {
            return;
        }

        if (false === mkdir($path, 0700, true) && false === is_dir($path)) {
            throw new ZipArchiveExtractionException(
                sprintf('Cannot create %s: %s', $context, $entryName),
            );
        }
    }

    private static function assertNoSymlinkInTargetPath(string $extractRoot, string $targetPath): void
    {
        $normalizedRoot = rtrim(str_replace('\\', '/', $extractRoot), '/');
        $normalizedTarget = str_replace('\\', '/', $targetPath);

        if (false === str_starts_with($normalizedTarget, $normalizedRoot . '/') && $normalizedTarget !== $normalizedRoot) {
            return;
        }

        $relative = $normalizedTarget === $normalizedRoot
            ? ''
            : substr($normalizedTarget, strlen($normalizedRoot) + 1);

        if ($relative === '') {
            return;
        }

        $current = $extractRoot;
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '') {
                continue;
            }

            $current .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) {
                throw new ZipArchiveEntryRejectedException(
                    sprintf('ZIP entry path contains symlink: %s', $segment),
                );
            }
        }
    }

    private static function isUnsafeEntryName(string $entryName): bool
    {
        return str_starts_with($entryName, '/')
            || str_contains($entryName, '\\');
    }

    /**
     * @param array<string, int|string> $stat
     */
    private static function validateEntrySize(array $stat): void
    {
        $size = (int) ($stat['size'] ?? -1);
        if ($size < 0) {
            return;
        }

        if ($size > self::MAX_ENTRY_UNCOMPRESSED_BYTES) {
            throw new ZipArchiveLimitExceededException(
                sprintf('ZIP entry uncompressed size too large: %d bytes', $size),
            );
        }
    }

    /**
     * @param array<string, int|string> $stat
     */
    private static function validateCompressionRatio(array $stat): void
    {
        $size = (int) ($stat['size'] ?? 0);
        $compressed = (int) ($stat['comp_size'] ?? 0);
        if ($size > 0 && $compressed > 0 && $size > $compressed * self::MAX_COMPRESSION_RATIO) {
            throw new ZipArchiveLimitExceededException(
                'ZIP compression ratio too high. Possible zip bomb attack.',
            );
        }
    }

    private static function resolveSafeTargetPath(string $extractRoot, string $entryName): ?string
    {
        $relative = str_replace('\\', '/', $entryName);
        $relative = ltrim($relative, '/');
        if ($relative === '') {
            return $extractRoot;
        }

        $relative = rtrim($relative, '/');
        /** @var list<string> $segments */
        $segments = explode('/', $relative);

        $target = $extractRoot;
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if (
                $segment === '..'
                || (PHP_OS_FAMILY === 'Windows' && $segment !== rtrim($segment, ' .'))
            ) {
                return null;
            }
            $target .= DIRECTORY_SEPARATOR . $segment;
        }

        $rootPrefix = rtrim(str_replace('\\', '/', $extractRoot), '/') . '/';
        $targetNormalized = str_replace('\\', '/', $target) . '/';
        if (!str_starts_with($targetNormalized, $rootPrefix)) {
            return null;
        }

        return $target;
    }
}