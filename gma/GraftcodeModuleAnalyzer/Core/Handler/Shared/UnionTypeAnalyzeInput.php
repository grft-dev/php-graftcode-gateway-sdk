<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use GraftcodeProtocol\Enums\IsNullable;

/** Input for TYPE_USAGE_UNION encoding: [IS_NULLABLE, ...TYPE_USAGE_NODE[]]. */
final readonly class UnionTypeAnalyzeInput
{
    /**
     * @param list<\ReflectionType|object> $memberTypes Each member analyzed as its own TYPE_USAGE_NODE
     */
    public function __construct(
        public IsNullable $unionIsNullable,
        public array $memberTypes,
    ) {
    }
}