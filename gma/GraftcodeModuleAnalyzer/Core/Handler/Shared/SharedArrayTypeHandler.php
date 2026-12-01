<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use Exception;
use GraftcodeModuleAnalyzer\Utils\Const\Chars;
use GraftcodeModuleAnalyzer\Utils\Const\Types;
use GraftcodeModuleAnalyzer\Core\Handler\{
    Handlers,
    HandlersInterface
};
use GraftcodeModuleAnalyzer\Utils\TypeNameResolver;
use GraftcodeProtocol\{
    Enums\IsNullable,
    Enums\RuntimeName,
    Enums\UnifiedGraftModelType,
    Models\UnifiedGraftModel
};

/**
 * Handler for array types.
 * Produces nested structure: TYPE_USAGE -> TYPE_USAGE_ARRAY
 * TYPE_USAGE_ARRAY payload: [IS_NULLABLE, ARRAY_DIMENSION, TYPE_USAGE_NODE]
 */
final class SharedArrayTypeHandler extends SharedTypeHandler
{
    /**
     * @throws Exception
     */
    public function generateUnifiedGraftModel(
        mixed $analyzedObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): UnifiedGraftModel {
        try {
            // TYPE_USAGE wraps TYPE_USAGE_ARRAY per specification
            $typeUsageWrapper = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::TYPE_USAGE
            );

            $typeName = $this->extractTypeName($analyzedObject);
            $isNullable = $this->getIsNullable($analyzedObject, $typeName);
            
            // Calculate array dimension (count of [] in type name)
            $arrayDimension = $this->calculateArrayDimension($typeName);
            
            // Extract element type (remove [] brackets or read from PHPDoc)
            $elementTypeName = $this->resolveElementType($typeName, $handlers);

            $elementTypeNode = $this->generateElementTypeUsageNode(
                $elementTypeName,
                $parentCommand,
                $handlers
            );

            // If no handler found, create a default primitive type node
            if (null === $elementTypeNode) {
                $resolvedElementType = TypeNameResolver::resolveRelativeTypeName($elementTypeName, $handlers);
                $elementTypeNode = $this->buildPrimitiveTypeUsage(
                    $resolvedElementType,
                    IsNullable::FALSE->value,
                    $handlers
                )->getPayloadByIndex(0);
            }

            // TYPE_USAGE_ARRAY payload: ENUM:IS_NULLABLE, INT:ARRAY_DIMENSION, <TYPE_USAGE_NODE>
            $arrayTypeUsage = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::TYPE_USAGE_ARRAY
            );
            $arrayTypeUsage = $arrayTypeUsage->addArgToPayload($isNullable);
            $arrayTypeUsage = $arrayTypeUsage->addArgToPayload($arrayDimension);
            $arrayTypeUsage = $arrayTypeUsage->addArgToPayload($elementTypeNode);

            // Wrap in TYPE_USAGE
            return $typeUsageWrapper->addArgToPayload($arrayTypeUsage);
        } catch (Exception $e) {
            $this->logger->trackError('Error generating array type model', [
                'exception' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Counts only trailing {@code []} suffixes (PHPDoc {@code array<string[]>[]} keeps inner brackets).
     */
    private function calculateArrayDimension(string $typeName): int
    {
        [, $dimension] = $this->splitTrailingArraySuffixes($typeName);

        if ($dimension === 0 && strtolower(trim($typeName)) === Types::ARRAY) {
            return 1;
        }

        return $dimension;
    }

    /**
     * Element type before trailing {@code []} suffixes (generics may contain their own {@code []}).
     */
    private function extractElementType(string $typeName): string
    {
        [$elementType, $dimension] = $this->splitTrailingArraySuffixes($typeName);

        if ($dimension === 0 && strtolower(trim($typeName)) === Types::ARRAY) {
            return Types::MIXED;
        }

        if ($elementType === '' || strtolower($elementType) === Types::ARRAY) {
            return Types::MIXED;
        }

        return $elementType;
    }

    /**
     * @return array{0: string, 1: int} Base type name and trailing dimension count.
     */
    private function splitTrailingArraySuffixes(string $typeName): array
    {
        $dimension = 0;
        $base = rtrim($typeName);
        $base = rtrim(preg_replace('/\|\s*' . preg_quote(Types::NULL, '/') . '$/i', '', $base) ?? $base);
        $base = ltrim(preg_replace('/^' . preg_quote(Types::NULL, '/') . '\s*\|\s*/i', '', $base) ?? $base);

        while (str_ends_with($base, Chars::EMPTY_ARRAY)) {
            $dimension++;
            $base = substr($base, 0, -strlen(Chars::EMPTY_ARRAY));
        }

        return [$base, $dimension];
    }

    private function resolveElementType(string $typeName, Handlers $handlers): string
    {
        if ($handlers->LIST_ARRAY_ELEMENT_TYPE_NAME !== '') {
            $elementType = $handlers->LIST_ARRAY_ELEMENT_TYPE_NAME;
            $handlers->LIST_ARRAY_ELEMENT_TYPE_NAME = '';

            return TypeNameResolver::resolveRelativeTypeName($elementType, $handlers);
        }

        if ($handlers->LIST_ARRAY_ELEMENT_TYPE_STACK !== []) {
            $elementType = array_shift($handlers->LIST_ARRAY_ELEMENT_TYPE_STACK);

            return TypeNameResolver::resolveRelativeTypeName($elementType, $handlers);
        }

        $elementType = $this->extractElementType($typeName);

        if ($elementType !== Types::MIXED) {
            return TypeNameResolver::resolveRelativeTypeName($elementType, $handlers);
        }

        $parameterName = $handlers->CURRENT_REFLECTION_PARAMETER_NAME !== ''
            ? $handlers->CURRENT_REFLECTION_PARAMETER_NAME
            : null;

        $fromDocblock = TypeNameResolver::parseArrayElementTypeFromDocblock(
            $handlers->CURRENT_REFLECTION_METHOD,
            $parameterName
        );

        if ($fromDocblock !== null) {
            return TypeNameResolver::resolveRelativeTypeName($fromDocblock, $handlers);
        }

        return Types::MIXED;
    }

    /**
     * @throws Exception
     */
    private function generateElementTypeUsageNode(
        string $elementTypeName,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): ?UnifiedGraftModel {
        $elementTypeObject = new readonly class($elementTypeName) {
            public function __construct(public string $type) {}

            public function __toString(): string
            {
                return $this->type;
            }
        };

        if ($elementTypeName === Types::VOID || strtolower($elementTypeName) === Types::VOID) {
            return $this->dispatchElementTypeHandler(
                UnifiedGraftModelType::TYPE_USAGE_VOID,
                $elementTypeObject,
                $parentCommand,
                $handlers
            );
        }

        if (
            $elementTypeName === Types::ARRAY
            || strtolower($elementTypeName) === Types::ARRAY
            || $this->isBracketArrayTypeNotation($elementTypeName)
        ) {
            return $this->dispatchElementTypeHandler(
                UnifiedGraftModelType::TYPE_USAGE_ARRAY,
                $elementTypeObject,
                $parentCommand,
                $handlers
            );
        }

        if (
            strlen($elementTypeName) === 1
            && ctype_upper($elementTypeName)
            && !in_array(strtolower($elementTypeName), ['i', 'o', 'a', 'e'], true)
        ) {
            return $this->dispatchElementTypeHandler(
                UnifiedGraftModelType::TYPE_USAGE_GENERIC_ALIAS,
                $elementTypeObject,
                $parentCommand,
                $handlers
            );
        }

        if (str_contains($elementTypeName, '<')) {
            return $this->dispatchElementTypeHandler(
                UnifiedGraftModelType::TYPE_USAGE_GENERIC,
                $elementTypeObject,
                $parentCommand,
                $handlers
            );
        }

        return $this->dispatchElementTypeHandler(
            UnifiedGraftModelType::TYPE_USAGE_PRIMITIVE,
            $elementTypeObject,
            $parentCommand,
            $handlers
        );
    }

    /**
     * @throws Exception
     */
    private function dispatchElementTypeHandler(
        UnifiedGraftModelType $handlerType,
        object $elementTypeObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): ?UnifiedGraftModel {
        $handler = $handlers->SHARED_HANDLER[$handlerType->value] ?? null;
        if (!$handler instanceof HandlersInterface) {
            return null;
        }

        $generated = $handler->generateUnifiedGraftModel($elementTypeObject, $parentCommand, $handlers);

        return $this->unwrapTypeUsageWrapper($generated);
    }
}
