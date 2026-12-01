<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils;

use RuntimeException;

use function bin2hex;
use function dirname;
use function file_exists;
use function fileowner;
use function fileperms;
use function getenv;
use function is_dir;
use function is_link;
use function mkdir;
use function posix_geteuid;
use function random_bytes;
use function realpath;
use function rtrim;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function sys_get_temp_dir;
use function trim;

/**
 * Writable, isolated directory for one GMA PHP analysis run (blob download, ZIP extract, deps).
 * Configure via GMA_PHP_WORK_ROOT in container (see src/php/Dockerfile).
 */
final class AnalysisWorkspace
{
    public const string WORK_ROOT_ENV = 'GMA_PHP_WORK_ROOT';

    private const string EPHEMERAL_RUN_PREFIX = 'gma-php-run-';

    public static function getWorkRoot(): string
    {
        $configured = trim((string) ($_ENV[self::WORK_ROOT_ENV] ?? getenv(self::WORK_ROOT_ENV) ?: ''));
        if ($configured !== '') {
            return self::normalizeConfiguredRoot($configured);
        }

        return rtrim(sys_get_temp_dir(), '/\\');
    }

    private static function normalizeConfiguredRoot(string $configured): string
    {
        $normalized = rtrim($configured, '/\\');
        if ($normalized === '') {
            return DIRECTORY_SEPARATOR;
        }

        if (preg_match('/^[A-Za-z]:$/', $normalized) === 1) {
            return $normalized . DIRECTORY_SEPARATOR;
        }

        return $normalized;
    }

    /**
     * Creates a unique subdirectory under the work root (mode 0700).
     */
    public static function createRunDirectory(): string
    {
        $configured = trim((string) ($_ENV[self::WORK_ROOT_ENV] ?? getenv(self::WORK_ROOT_ENV) ?: ''));
        if ($configured === '') {
            return self::createEphemeralRunDirectoryInSystemTemp();
        }

        $root = self::normalizeConfiguredRoot($configured);
        self::ensureSafeConfiguredWorkRoot($root);
        self::assertSafeExistingPathChain($root);

        $runDir = $root . DIRECTORY_SEPARATOR . 'run-' . bin2hex(random_bytes(8));
        if (false === mkdir($runDir, 0700, false)) {
            throw new RuntimeException(sprintf('Cannot create GMA PHP run workspace: %s', $runDir));
        }

        return $runDir;
    }

    private static function createEphemeralRunDirectoryInSystemTemp(): string
    {
        $tempRoot = rtrim(sys_get_temp_dir(), '/\\');
        $runDir = $tempRoot . DIRECTORY_SEPARATOR . self::EPHEMERAL_RUN_PREFIX . bin2hex(random_bytes(16));
        if (false === mkdir($runDir, 0700, true)) {
            throw new RuntimeException(sprintf('Cannot create GMA PHP ephemeral run workspace: %s', $runDir));
        }

        return $runDir;
    }

    private static function ensureSafeConfiguredWorkRoot(string $root): void
    {
        if (is_link($root)) {
            throw new RuntimeException(sprintf('GMA PHP work root must not be a symlink: %s', $root));
        }

        self::assertSafeExistingPathChain($root);

        if (false === is_dir($root)) {
            $parent = dirname($root);
            if ($parent === $root || false === is_dir($parent)) {
                throw new RuntimeException(sprintf(
                    'GMA PHP work root parent must exist before workspace creation: %s',
                    $parent,
                ));
            }

            if (false === mkdir($root, 0700, false) && false === is_dir($root)) {
                throw new RuntimeException(sprintf('Cannot create GMA PHP work root: %s', $root));
            }
        }

        self::assertSafeExistingPathChain($root);

        $resolved = realpath($root);
        if (false === $resolved) {
            throw new RuntimeException(sprintf('Cannot resolve GMA PHP work root: %s', $root));
        }

        self::assertWorkRootOwnedByCurrentUser($resolved, $root);
    }

    private static function assertWorkRootOwnedByCurrentUser(string $resolved, string $displayPath): void
    {
        if (false === function_exists('posix_geteuid')) {
            return;
        }

        $owner = fileowner($resolved);
        $euid = posix_geteuid();
        if (false !== $owner && $owner !== $euid) {
            throw new RuntimeException(sprintf(
                'GMA PHP work root must be owned by the current user: %s',
                $displayPath,
            ));
        }
    }

    private static function assertSafeExistingPathChain(string $targetPath): void
    {
        foreach (self::existingPathPrefixes($targetPath) as $componentPath) {
            if (is_link($componentPath)) {
                throw new RuntimeException(sprintf(
                    'GMA PHP work root path must not contain a symlink: %s',
                    $componentPath,
                ));
            }

            if (false === is_dir($componentPath)) {
                continue;
            }

            self::assertDirectoryRestrictedWhenOwnedByCurrentUser($componentPath);
        }
    }

    /**
     * @return list<string>
     */
    private static function existingPathPrefixes(string $path): array
    {
        $path = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
        if ($path === '') {
            return [];
        }

        $prefixes = [];

        if (PHP_OS_FAMILY === 'Windows' && preg_match('/^([A-Za-z]:)(.*)$/', $path, $matches) === 1) {
            $current = $matches[1] . DIRECTORY_SEPARATOR;
            if (file_exists($current) || is_link($current)) {
                $prefixes[] = $current;
            }

            $rest = trim($matches[2], DIRECTORY_SEPARATOR);
            if ($rest === '') {
                return $prefixes;
            }

            foreach (explode(DIRECTORY_SEPARATOR, $rest) as $segment) {
                if ($segment === '') {
                    continue;
                }

                $current .= $segment;
                if (file_exists($current) || is_link($current)) {
                    $prefixes[] = $current;
                }

                $current .= DIRECTORY_SEPARATOR;
            }

            return $prefixes;
        }

        $absolute = str_starts_with($path, DIRECTORY_SEPARATOR);
        $segments = explode(DIRECTORY_SEPARATOR, ltrim($path, DIRECTORY_SEPARATOR));
        $current = $absolute ? DIRECTORY_SEPARATOR : '';

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }

            if ($absolute && $current === DIRECTORY_SEPARATOR) {
                $current = DIRECTORY_SEPARATOR . $segment;
            } elseif ($current === '' || str_ends_with($current, DIRECTORY_SEPARATOR)) {
                $current .= $segment;
            } else {
                $current .= DIRECTORY_SEPARATOR . $segment;
            }

            if (file_exists($current) || is_link($current)) {
                $prefixes[] = $current;
            }
        }

        return $prefixes;
    }

    private static function assertDirectoryRestrictedWhenOwnedByCurrentUser(string $directory): void
    {
        $resolved = realpath($directory);
        if (false === $resolved) {
            throw new RuntimeException(sprintf('Cannot resolve directory on work root path: %s', $directory));
        }

        if (false === self::shouldEnforceWritableModeChecks($resolved)) {
            return;
        }

        if (function_exists('posix_geteuid')) {
            $owner = fileowner($resolved);
            $euid = posix_geteuid();
            if (false === $owner || $owner !== $euid) {
                return;
            }
        }

        if (PHP_OS_FAMILY !== 'Windows') {
            $perms = fileperms($resolved);
            if (false !== $perms && ($perms & 0o022) !== 0) {
                throw new RuntimeException(sprintf(
                    'GMA PHP work root path must not be group- or world-writable: %s',
                    $directory,
                ));
            }
        }
    }

    private static function shouldEnforceWritableModeChecks(string $resolved): bool
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return true;
        }

        $normalized = rtrim(str_replace('\\', '/', $resolved), '/');
        if ($normalized === '') {
            $normalized = '/';
        }

        /** @var list<string> $excluded */
        $excluded = ['/', '/tmp', '/var/tmp', '/dev/shm'];

        return false === in_array($normalized, $excluded, true);
    }
}
