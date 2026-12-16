<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils\Exception;

use InvalidArgumentException;

final class EmptyUgmPackageVersionException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Version is empty');
    }
}