<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use GraftcodeModuleAnalyzer\Core\Handler\Handlers;
use GraftcodeProtocol\Enums\GraftCodePrimitiveType;
use GraftcodeProtocol\Enums\IsNullable;
use GraftcodeProtocol\Enums\RuntimeName;
use GraftcodeProtocol\Enums\UnifiedGraftModelType;
use GraftcodeProtocol\Models\UnifiedGraftModel;
use ReflectionClass;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionEnumUnitCase;

final class EnumUgmMetadataAppender
{
    public static function appendIfEnum(
        UnifiedGraftModel $command,
        ReflectionClass $clazz,
        Handlers $handlers
    ): UnifiedGraftModel {
        if (!$clazz->isEnum()) {
            return $command;
        }

        $reflectionEnum = new ReflectionEnum($clazz->getName());
        $backingType = $reflectionEnum->isBacked()
            ? $reflectionEnum->getBackingType()->getName()
            : 'int';

        $underlyingUsage = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE]
            ->generateUnifiedGraftModel($backingType, $command, $handlers);

        if ($underlyingUsage instanceof UnifiedGraftModel) {
            $command = $command->addArgToPayload(new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::ENUM_UNDERLYING_TYPE,
                [$underlyingUsage]
            ));
        }

        foreach ($reflectionEnum->getCases() as $ordinal => $case) {
            $name = $case->getName();
            $literal = self::resolveCaseLiteral($case, $ordinal);
            $primitive = is_int($literal) || (is_string($literal) && ctype_digit($literal))
                ? GraftCodePrimitiveType::INTEGER
                : GraftCodePrimitiveType::STRING;
            $literalText = is_string($literal) ? $literal : (string) $literal;

            $memberValueUsage = self::buildLiteralTypeUsage($command->getRuntimeName(), $primitive, $literalText);
            $command = $command->addArgToPayload(new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::ENUM_MEMBER,
                [$name, $memberValueUsage]
            ));
        }

        return $command;
    }

    private static function resolveCaseLiteral(ReflectionEnumUnitCase $case, int $ordinal): string|int
    {
        if ($case instanceof ReflectionEnumBackedCase) {
            return $case->getBackingValue();
        }

        return $ordinal;
    }

    private static function buildLiteralTypeUsage(
        RuntimeName $runtimeName,
        GraftCodePrimitiveType $primitive,
        string $literalText
    ): UnifiedGraftModel {
        return new UnifiedGraftModel(
            $runtimeName,
            UnifiedGraftModelType::TYPE_USAGE_PRIMITIVE,
            [
                IsNullable::FALSE->value,
                '',
                $literalText,
                $primitive->value,
                '',
                '',
            ]
        );
    }
}