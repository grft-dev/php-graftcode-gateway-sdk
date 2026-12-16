<?php

declare(strict_types=1);

namespace GraftcodeProtocol\Versioning;

use GraftcodeProtocol\Enums\PackageManager;

final class HostedRuntimePackageManager
{
    private function __construct()
    {
    }

    public static function fromRuntimeLabel(?string $runtimeLabel): PackageManager
    {
        if ($runtimeLabel === null || trim($runtimeLabel) === '') {
            return PackageManager::CANONICAL;
        }

        $normalized = strtolower(trim($runtimeLabel));

        return match ($normalized) {
            'jvm', 'java', 'maven' => PackageManager::MAVEN,
            'netcore', 'clr', 'dotnet', '.net' => PackageManager::NUGET,
            'nodejs', 'node', 'javascript', 'js', 'npm', '7' => PackageManager::NPM,
            'python', 'pypi', 'pip' => PackageManager::PYTHON,
            'ruby', 'rubygems', 'gem', '6' => PackageManager::RUBYGEMS,
            'php', 'composer' => PackageManager::COMPOSER,
            default => PackageManager::CANONICAL,
        };
    }
}