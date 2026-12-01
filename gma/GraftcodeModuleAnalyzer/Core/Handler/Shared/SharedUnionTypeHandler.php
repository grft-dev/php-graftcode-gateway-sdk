<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use Exception;
use GraftcodeModuleAnalyzer\Core\Handler\Handlers;
use GraftcodeModuleAnalyzer\Utils\Const\Types;
use GraftcodeProtocol\{
    Enums\RuntimeName,
    Enums\UnifiedGraftModelType,
    Models\UnifiedGraftModel
};

/** TYPE_USAGE_UNION payload: [IS_NULLABLE, ...TYPE_USAGE_NODE[]]. */
final class SharedUnionTypeHandler extends SharedTypeHandler
{
    /**
     * @throws Exception
     */
    public function generateUnifiedGraftModel(
        mixed $analyzedObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): UnifiedGraftModel {
        if (!$analyzedObject instanceof UnionTypeAnalyzeInput) {
            throw new \InvalidArgumentException('SharedUnionTypeHandler expects UnionTypeAnalyzeInput.');
        }

        $command = new UnifiedGraftModel(
            RuntimeName::PHP,
            UnifiedGraftModelType::TYPE_USAGE_UNION,
        );
        $command = $command->addArgToPayload($analyzedObject->unionIsNullable->value);

        foreach ($analyzedObject->memberTypes as $memberType) {
            $memberNode = $this->memberToTypeUsageNode($memberType, $parentCommand, $handlers);
            $command = $command->addArgToPayload($memberNode);
        }

        return $command;
    }

    /**
     * @throws Exception
     */
    private function memberToTypeUsageNode(
        mixed $memberType,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): UnifiedGraftModel {
        if (is_string($memberType)) {
            $memberType = new readonly class ($memberType) {
                public function __construct(public string $type) {}

                public function __toString(): string
                {
                    return $this->type;
                }
            };
        }

        $typeUsageHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE->value] ?? null;
        if (!$typeUsageHandler instanceof SharedTypeHandler) {
            throw new Exception('TYPE_USAGE handler is not available for union member encoding.');
        }

        $wrapped = $typeUsageHandler->generateUnifiedGraftModel($memberType, $parentCommand, $handlers);

        return $this->unwrapTypeUsageWrapper($wrapped);
    }
}