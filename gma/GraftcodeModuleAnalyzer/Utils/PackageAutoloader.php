<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils;

use function array_filter;
use function array_values;
use function dirname;
use function file_exists;
use function is_dir;
use function is_file;
use function is_readable;
use function json_decode;
use function rtrim;
use function spl_autoload_register;
use function spl_autoload_unregister;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function uksort;

final class PackageAutoloader
{
    private const int MAX_COMPOSER_SEARCH_DEPTH = 4;

    /** @var list<callable(string): void> */
    private static array $registered = [];

    /**
     * @return callable(string): void|null loader handle for unregister(), or null when nothing was registered
     */
    public static function registerFromProjectRoot(string $projectRoot): ?callable
    {
        $composerPath = $projectRoot . DIRECTORY_SEPARATOR . 'composer.json';
        if (false === is_readable($composerPath)) {
            return null;
        }

        $content = file_get_contents($composerPath);
        if (false === $content) {
            return null;
        }

        /** @var array<string, mixed>|null $composer */
        $composer = json_decode($content, true);
        if (false === is_array($composer)) {
            return null;
        }

        /** @var array<string, mixed> $psr4 */
        $psr4 = $composer['autoload']['psr-4'] ?? [];
        $projectPsr4 = self::buildProjectPsr4Map($projectRoot, is_array($psr4) ? $psr4 : []);
        if ($projectPsr4 === []) {
            return null;
        }

        $loader = static function (string $class) use ($projectPsr4): void {
            $file = self::resolvePsr4FilePath($class, $projectPsr4);
            if ($file !== null && is_file($file)) {
                require_once $file;
            }
        };

        spl_autoload_register($loader, prepend: true);
        self::$registered[] = $loader;

        return $loader;
    }

    public static function resolveClassFilePath(string $projectRoot, string $class): ?string
    {
        $classMapFile = $projectRoot
            . DIRECTORY_SEPARATOR
            . 'vendor'
            . DIRECTORY_SEPARATOR
            . 'composer'
            . DIRECTORY_SEPARATOR
            . 'autoload_classmap.php';
        if (is_readable($classMapFile)) {
            /** @var array<string, string> $classMap */
            $classMap = require $classMapFile;
            if (isset($classMap[$class]) && is_file($classMap[$class])) {
                return $classMap[$class];
            }
        }

        $psr4File = $projectRoot
            . DIRECTORY_SEPARATOR
            . 'vendor'
            . DIRECTORY_SEPARATOR
            . 'composer'
            . DIRECTORY_SEPARATOR
            . 'autoload_psr4.php';
        if (is_readable($psr4File)) {
            /** @var array<string, list<string>> $vendorPsr4 */
            $vendorPsr4 = require $psr4File;
            $fromVendor = self::resolvePsr4FilePath($class, $vendorPsr4);
            if ($fromVendor !== null) {
                return $fromVendor;
            }
        }

        $composerPath = $projectRoot . DIRECTORY_SEPARATOR . 'composer.json';
        if (false === is_readable($composerPath)) {
            return null;
        }

        $content = file_get_contents($composerPath);
        if (false === $content) {
            return null;
        }

        /** @var array<string, mixed>|null $composer */
        $composer = json_decode($content, true);
        if (false === is_array($composer)) {
            return null;
        }

        /** @var array<string, string> $psr4 */
        $psr4 = $composer['autoload']['psr-4'] ?? [];
        if ($psr4 === []) {
            return null;
        }

        return self::resolvePsr4FilePath($class, self::buildProjectPsr4Map($projectRoot, $psr4));
    }

    /**
     * @param array<string, mixed> $psr4
     *
     * @return array<string, list<string>>
     */
    private static function buildProjectPsr4Map(string $projectRoot, array $psr4): array
    {
        $projectPsr4 = [];
        foreach ($psr4 as $prefix => $relativeDir) {
            if (!is_string($prefix)) {
                continue;
            }

            $relativeDirs = match (true) {
                is_string($relativeDir) => [$relativeDir],
                is_array($relativeDir) => $relativeDir,
                default => [],
            };

            $baseDirs = [];
            foreach ($relativeDirs as $dir) {
                if (!is_string($dir)) {
                    continue;
                }

                $baseDirs[] = $projectRoot
                    . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, rtrim($dir, '/\\'));
            }

            if ($baseDirs !== []) {
                $projectPsr4[$prefix] = $baseDirs;
            }
        }

        return $projectPsr4;
    }

    /**
     * @param array<string, list<string>> $psr4
     */
    private static function resolvePsr4FilePath(string $class, array $psr4): ?string
    {
        uksort($psr4, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($psr4 as $prefix => $baseDirs) {
            if (false === str_starts_with($class, $prefix)) {
                continue;
            }

            $relativeClass = substr($class, strlen($prefix));
            $relativePath = str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';

            foreach ($baseDirs as $baseDir) {
                if (!is_string($baseDir)) {
                    continue;
                }

                $file = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . $relativePath;
                if (is_file($file)) {
                    return $file;
                }
            }

            continue;
        }

        return null;
    }

    public static function resolveProjectRoot(string $path): ?string
    {
        $root = is_dir($path) ? $path : dirname($path);

        for ($depth = 0; $depth <= self::MAX_COMPOSER_SEARCH_DEPTH; ++$depth) {
            if (file_exists($root . DIRECTORY_SEPARATOR . 'composer.json')) {
                return $root;
            }

            $parent = dirname($root);
            if ($parent === $root) {
                break;
            }

            $root = $parent;
        }

        return null;
    }

    public static function unregister(callable $loader): void
    {
        spl_autoload_unregister($loader);
        self::$registered = array_values(array_filter(
            self::$registered,
            static fn(callable $registered): bool => $registered !== $loader,
        ));
    }

    public static function unregisterAll(): void
    {
        foreach (self::$registered as $loader) {
            spl_autoload_unregister($loader);
        }
        self::$registered = [];
    }
}
