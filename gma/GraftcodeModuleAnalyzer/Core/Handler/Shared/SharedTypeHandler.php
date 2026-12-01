<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use Exception;
use GraftcodeModuleAnalyzer\Core\Handler\{
    BaseHandler,
    Handlers,
    HandlersInterface
};
use GraftcodeModuleAnalyzer\Utils\{
    AsyncWrapperTypeHelper,
    Const\SpecialChars,
    Const\GraftCodePrimitiveTypeMapping,
    Const\Types,
    TypeAssemblyResolver,
    TypeNameResolver
};
use GraftcodeProtocol\{
    Enums\IsNullable,
    Enums\RuntimeName,
    Enums\UnifiedGraftModelType,
    Models\UnifiedGraftModel,
    Models\UnifiedGraftModelInterface
};
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

class SharedTypeHandler extends BaseHandler implements HandlersInterface
{
    /**
     * Generates a UnifiedGraftModel for TYPE_USAGE.
     * 
     * This handler dispatches to specialized handlers based on the type:
     * - TYPE_USAGE_VOID for void types
     * - TYPE_USAGE_ARRAY for array types
     * - TYPE_USAGE_GENERIC for generic types
     * - TYPE_USAGE_PRIMITIVE for primitive types
     * 
     * Output structure (nested, matching netcore/JVM/Python/Node.js):
     * TYPE_USAGE (wrapper) -> payload[0] = specialized subtype model
     * 
     * For primitive types: TYPE_USAGE -> TYPE_USAGE_PRIMITIVE
     *   TYPE_USAGE_PRIMITIVE payload: [IS_NULLABLE, NAMESPACE, TYPENAME, PRIMITIVE_TYPE, ASSEMBLY_NAME, ASSEMBLY_VERSION]
     * 
     * For array types: TYPE_USAGE -> TYPE_USAGE_ARRAY
     *   TYPE_USAGE_ARRAY payload: [IS_NULLABLE, ARRAY_DIMENSION, TYPE_USAGE_NODE]
     * 
     * For void types: TYPE_USAGE -> TYPE_USAGE_VOID
     *   TYPE_USAGE_VOID payload: [] (empty)
     * 
     * For generic types: TYPE_USAGE -> TYPE_USAGE_GENERIC
     *   TYPE_USAGE_GENERIC payload: [IS_NULLABLE, GENERIC_NAME, TYPE_USAGE_NODE[]]
     * 
     * @param mixed $analyzedObject The object being analyzed (ReflectionType, etc.)
     * @param UnifiedGraftModel $parentCommand The parent command
     * @param Handlers $handlers Collection of handlers
     * @return UnifiedGraftModel
     * @throws Exception
     */
    public function generateUnifiedGraftModel(
        mixed $analyzedObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): UnifiedGraftModelInterface {
        try {
            $handlers->LIST_ARRAY_ELEMENT_TYPE_NAME = '';
            $handlers->LIST_ARRAY_ELEMENT_TYPE_STACK = [];
            $typeName = $this->extractTypeName($analyzedObject);

            $listAsBracketArray = $this->normalizeListGenericToBracketNotation($typeName);
            if ($listAsBracketArray !== null) {
                $typeName = $listAsBracketArray['bracketType'];
                $handlers->LIST_ARRAY_ELEMENT_TYPE_STACK = $listAsBracketArray['nestedElementOverrides'];
                $handlers->LIST_ARRAY_ELEMENT_TYPE_NAME = $listAsBracketArray['elementType'];
                $analyzedObject = new readonly class($typeName) {
                    public function __construct(public string $type) {}
                    public function __toString(): string
                    {
                        return $this->type;
                    }
                };
            }

            $unwrappedAsync = AsyncWrapperTypeHelper::tryUnwrap($typeName);
            if ($unwrappedAsync !== null) {
                if ($unwrappedAsync === AsyncWrapperTypeHelper::VOID_INNER) {
                    $voidHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_VOID->value] ?? null;
                    if ($voidHandler instanceof HandlersInterface) {
                        return $voidHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
                    }
                }

                $innerTypeObject = new readonly class($unwrappedAsync) {
                    public function __construct(public string $type) {}
                    public function __toString(): string { return $this->type; }
                };

                return $this->generateUnifiedGraftModel($innerTypeObject, $parentCommand, $handlers);
            }

            // Dispatch to appropriate handler based on type detection (similar to netcore)
            // Check for void first
            if ($typeName === Types::VOID || strtolower($typeName) === Types::VOID) {
                $voidHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_VOID->value] ?? null;
                if ($voidHandler instanceof HandlersInterface) {
                    return $voidHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
                }
            }

            // Bracket arrays before generic syntax (e.g. list<array<K,V>> → array<K,V>[])
            if (
                $typeName === Types::ARRAY
                || strtolower($typeName) === Types::ARRAY
                || $this->isBracketArrayTypeNotation($typeName)
            ) {
                $arrayHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_ARRAY->value] ?? null;
                if ($arrayHandler instanceof HandlersInterface) {
                    return $arrayHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
                }
            }

            if (str_contains($typeName, '<')) {
                $genericHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_GENERIC->value] ?? null;
                if ($genericHandler instanceof HandlersInterface) {
                    return $genericHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
                }
            }

            // Check for generic type parameters (single uppercase letters like T, K, V)
            if (strlen($typeName) === 1 && ctype_upper($typeName) && !in_array(strtolower($typeName), ['i', 'o', 'a', 'e'])) {
                $aliasHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_GENERIC_ALIAS->value] ?? null;
                if ($aliasHandler instanceof HandlersInterface) {
                    return $aliasHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
                }
            }

            $unionEncoded = $this->tryEncodeUnionType($analyzedObject, $typeName, $parentCommand, $handlers);
            if ($unionEncoded !== null) {
                return $unionEncoded;
            }

            // Default to primitive handler
            $primitiveHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_PRIMITIVE->value] ?? null;
            if ($primitiveHandler instanceof HandlersInterface) {
                return $primitiveHandler->generateUnifiedGraftModel($analyzedObject, $parentCommand, $handlers);
            }

            // Fallback to original implementation if handlers not available
            $type = $this->getTypeDescription($analyzedObject);
            $this->logger->trackVerbose(sprintf('Generating type usage model for type: {%s}', $type), [
                'type' => $type
            ]);

            $typeUsageWrapper = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::TYPE_USAGE
            );

            $primitiveType = $this->mapToPrimitiveType($typeName);
            $isNullable = $this->getIsNullable($analyzedObject, $typeName);
            $namespace = TypeNameResolver::extractNamespace($typeName);
            $typeShortName = TypeNameResolver::extractShortName($typeName);
            $assembly = TypeAssemblyResolver::resolve($typeName, $primitiveType, $handlers);

            $command = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::TYPE_USAGE_PRIMITIVE
            );
            $command = $command->addArgToPayload($isNullable);
            $command = $command->addArgToPayload($namespace);
            $command = $command->addArgToPayload($typeShortName);
            $command = $command->addArgToPayload($primitiveType);
            $command = $command->addArgToPayload($assembly['assemblyName']);
            $command = $command->addArgToPayload($assembly['assemblyVersion']);

            $this->logger->trackVerbose(sprintf('Type usage model generated for type: {%s}, primitive type: {%s}', $typeName, $primitiveType), [
                'typeName' => $typeName,
                'primitiveType' => $primitiveType
            ]);

            return $typeUsageWrapper->addArgToPayload($command);
        } catch (Exception $e) {
            $typeDescription = $this->getTypeDescription($analyzedObject);
            $this->logger->trackError(sprintf('Error generating type usage model for: {%s}', $typeDescription), [
                'analyzedObject' => $typeDescription,
                'exception' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    protected function extractTypeName(object $analyzedObject): string
    {
        return match (true) {
            $analyzedObject instanceof ReflectionNamedType => $this->handleNamedType($analyzedObject),
            $analyzedObject instanceof ReflectionUnionType => $this->handleUnionType($analyzedObject),
            $analyzedObject instanceof ReflectionIntersectionType => $this->handleIntersectionType($analyzedObject),
            $analyzedObject instanceof ReflectionClass => $analyzedObject->getName(),
            default => $this->handleGenericObject($analyzedObject)
        };
    }

    private function handleNamedType(ReflectionNamedType $type): string
    {
        return $type->getName();
    }

    private function handleUnionType(ReflectionUnionType $unionType): string
    {
        $types = [];
        foreach ($unionType->getTypes() as $type) {
            $types[] = match (true) {
                $type instanceof ReflectionNamedType => $type->getName(),
                default => (string) $type
            };
        }

        $nonNullTypes = array_values(array_filter(
            $types,
            static fn (string $typeName): bool => $typeName !== Types::NULL
        ));
        if (count($nonNullTypes) === 1 && count($nonNullTypes) < count($types)) {
            return $nonNullTypes[0];
        }

        return implode(SpecialChars::OR, $types);
    }

    private function handleIntersectionType(ReflectionIntersectionType $intersectionType): string
    {
        $types = [];
        foreach ($intersectionType->getTypes() as $type) {
            $types[] = match (true) {
                $type instanceof ReflectionNamedType => $type->getName(),
                default => (string) $type
            };
        }

        return implode(SpecialChars::END, $types);
    }

    private function handleGenericObject(object $analyzedObject): string
    {
        if (method_exists($analyzedObject, '__toString')) {
            return (string) $analyzedObject;
        }

        return get_class($analyzedObject);
    }

    protected function mapToPrimitiveType(string $typeName): int
    {
        $cleanTypeName = $this->normalizeTypeName($typeName);

        // Handle union types
        if (str_contains($cleanTypeName, SpecialChars::OR)) {
            return $this->handleUnionTypePrimitive($cleanTypeName);
        }

        // Handle intersection types (PHP 8.1+; no cross-runtime intersection syntax)
        if (str_contains($cleanTypeName, SpecialChars::END)) {
            return GraftCodePrimitiveTypeMapping::UNKNOWN;
        }

        // Handle array bracket notation when not dispatched to TYPE_USAGE_ARRAY
        if (str_ends_with($typeName, SpecialChars::SQUARE_BRACKET) || str_starts_with($typeName, Types::ARRAY)) {
            return GraftCodePrimitiveTypeMapping::UNKNOWN;
        }

        // Handle nullable types
        if (str_starts_with($cleanTypeName, SpecialChars::QUESTION_MARK)) {
            $cleanTypeName = substr($cleanTypeName, 1);
        }

        $graftCodePrimitiveType = GraftCodePrimitiveTypeMapping::fromString($cleanTypeName);
        if (null !== $graftCodePrimitiveType) {
            return $graftCodePrimitiveType;
        }

        // Handle class types and other complex types
        return $this->mapComplexType($cleanTypeName);
    }

    private function normalizeTypeName(string $typeName): string
    {
        return strtolower(
            str_replace([SpecialChars::BACKSLASH, 'System.', 'java.lang.'], '', trim($typeName))
        );
    }

    private function handleUnionTypePrimitive(string $unionType): int
    {
        $types = explode(SpecialChars::OR, $unionType);
        $types = array_map('trim', $types);

        if (in_array(Types::NULL, $types)) {
            $nonNullTypes = array_filter($types, fn($t) => $t !== Types::NULL);
            if (count($nonNullTypes) === 1) {
                $singleType = reset($nonNullTypes);
                return GraftCodePrimitiveTypeMapping::fromString($singleType) ?? GraftCodePrimitiveTypeMapping::UNKNOWN;
            }
        }

        // Multi-member unions / DNF (PHP 8.0–8.2+)
        return GraftCodePrimitiveTypeMapping::UNKNOWN;
    }

    private function mapComplexType(string $typeName): int
    {
        return match (true) {
            str_contains($typeName, Types::CLOSURE) || str_contains($typeName, Types::CALLABLE) => GraftCodePrimitiveTypeMapping::CLOSURE,
            default => GraftCodePrimitiveTypeMapping::GRAFT_TYPE
        };
    }

    private function getTypeDescription(object $analyzedObject): string
    {
        return match (true) {
            $analyzedObject instanceof ReflectionType, method_exists($analyzedObject, '__toString') => (string) $analyzedObject,
            $analyzedObject instanceof ReflectionClass => $analyzedObject->getName(),
            default => get_class($analyzedObject)
        };
    }

    /**
     * Determines if a type is nullable based on the analyzed object and type name.
     * A type is nullable if:
     * - The ReflectionNamedType allows null
     * - The type name contains 'null' in a union type
     * - The type name starts with '?' (PHP nullable type syntax)
     *
     * @param object $analyzedObject The analyzed object (ReflectionType, ReflectionClass, etc.)
     * @param string $typeName The extracted type name
     * @return int IsNullable::TRUE (1) if nullable, IsNullable::FALSE (0) otherwise
     */
    protected function getIsNullable(object $analyzedObject, string $typeName): int
    {
        // Check if ReflectionNamedType allows null
        if ($analyzedObject instanceof ReflectionNamedType && $analyzedObject->allowsNull()) {
            return IsNullable::TRUE->value;
        }

        // Check for union types with null
        if ($analyzedObject instanceof ReflectionUnionType) {
            foreach ($analyzedObject->getTypes() as $type) {
                if ($type instanceof ReflectionNamedType && $type->getName() === 'null') {
                    return IsNullable::TRUE->value;
                }
            }
        }

        // Check for PHP nullable type syntax (?Type)
        if (str_starts_with($typeName, SpecialChars::QUESTION_MARK)) {
            return IsNullable::TRUE->value;
        }

        // Check if type name contains 'null' in union
        if (str_contains($typeName, SpecialChars::OR)) {
            $types = explode(SpecialChars::OR, $typeName);
            $types = array_map('trim', $types);
            if (in_array(Types::NULL, $types, true)) {
                return IsNullable::TRUE->value;
            }
        }

        return IsNullable::FALSE->value;
    }

    /**
     * Builds TYPE_USAGE -> TYPE_USAGE_PRIMITIVE for a resolved type name.
     *
     * @throws Exception
     */
    protected function unwrapTypeUsageWrapper(UnifiedGraftModel $model): UnifiedGraftModel
    {
        if (
            $model->getUnifiedGraftModelType() === UnifiedGraftModelType::TYPE_USAGE
            && $model->getPayloadSize() === 1
            && $model->getPayloadByIndex(0) instanceof UnifiedGraftModel
        ) {
            return $model->getPayloadByIndex(0);
        }

        return $model;
    }

    protected function wrapTypeUsageNode(UnifiedGraftModel $innerNode): UnifiedGraftModel
    {
        $wrapper = new UnifiedGraftModel(
            RuntimeName::PHP,
            UnifiedGraftModelType::TYPE_USAGE,
        );

        return $wrapper->addArgToPayload($innerNode);
    }

  /**
     * Encode TYPE_USAGE_UNION when reflection or PHPDoc type string has ≥2 non-null members.
     *
     * @throws Exception
     */
    private function tryEncodeUnionType(
        mixed $analyzedObject,
        string $typeName,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): ?UnifiedGraftModelInterface {
        if (str_contains($typeName, SpecialChars::END)) {
            return null;
        }

        $unionHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE_UNION->value] ?? null;
        if (!$unionHandler instanceof SharedUnionTypeHandler) {
            return null;
        }

        if ($analyzedObject instanceof ReflectionUnionType) {
            if ($this->isNullableOnlyUnion($analyzedObject)) {
                return null;
            }
            return $this->encodeReflectionUnionType($analyzedObject, $parentCommand, $handlers, $unionHandler);
        }

        if (str_contains($typeName, SpecialChars::OR)) {
            if ($this->isNullableOnlyUnionString($typeName)) {
                return null;
            }
            return $this->encodeStringUnionType($typeName, $parentCommand, $handlers, $unionHandler);
        }

        return null;
    }

    /**
     * @throws Exception
     */
    private function encodeReflectionUnionType(
        ReflectionUnionType $unionType,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers,
        SharedUnionTypeHandler $unionHandler
    ): UnifiedGraftModelInterface {
        $memberTypes = [];
        $hasNull = false;

        foreach ($unionType->getTypes() as $type) {
            if ($type instanceof ReflectionNamedType && strtolower($type->getName()) === Types::NULL) {
                $hasNull = true;
                continue;
            }
            $memberTypes[] = $type;
        }

        if (count($memberTypes) < 2) {
            return null;
        }

        $unionIsNullable = $hasNull ? IsNullable::TRUE : IsNullable::FALSE;

        $unionNode = $unionHandler->generateUnifiedGraftModel(
            new UnionTypeAnalyzeInput($unionIsNullable, $memberTypes),
            $parentCommand,
            $handlers
        );

        return $this->wrapTypeUsageNode($unionNode);
    }

    /**
     * @throws Exception
     */
    private function encodeStringUnionType(
        string $typeName,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers,
        SharedUnionTypeHandler $unionHandler
    ): ?UnifiedGraftModelInterface {
        $parts = array_map('trim', explode(SpecialChars::OR, $typeName));
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        $hasNull = false;
        $nonNullParts = [];
        foreach ($parts as $part) {
            if (strtolower($part) === Types::NULL) {
                $hasNull = true;
                continue;
            }
            $nonNullParts[] = $part;
        }

        if (count($nonNullParts) < 2) {
            return null;
        }

        $memberTypes = [];
        foreach ($nonNullParts as $part) {
            $memberTypes[] = new readonly class ($part) {
                public function __construct(public string $type) {}

                public function __toString(): string
                {
                    return $this->type;
                }
            };
        }

        $unionIsNullable = $hasNull ? IsNullable::TRUE : IsNullable::FALSE;
        $unionNode = $unionHandler->generateUnifiedGraftModel(
            new UnionTypeAnalyzeInput($unionIsNullable, $memberTypes),
            $parentCommand,
            $handlers
        );

        return $this->wrapTypeUsageNode($unionNode);
    }

    private function isNullableOnlyUnion(ReflectionUnionType $unionType): bool
    {
        $nonNullCount = 0;
        $hasNull = false;

        foreach ($unionType->getTypes() as $type) {
            if ($type instanceof ReflectionNamedType && strtolower($type->getName()) === Types::NULL) {
                $hasNull = true;
                continue;
            }
            $nonNullCount++;
        }

        return $hasNull && $nonNullCount === 1;
    }

    private function isNullableOnlyUnionString(string $typeName): bool
    {
        $parts = array_map('trim', explode(SpecialChars::OR, $typeName));
        $hasNull = false;
        $nonNullCount = 0;

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (strtolower($part) === Types::NULL) {
                $hasNull = true;
                continue;
            }
            $nonNullCount++;
        }

        return $hasNull && $nonNullCount === 1;
    }

    public function buildPrimitiveTypeUsage(
        string $resolvedTypeName,
        int $isNullable,
        Handlers $handlers
    ): UnifiedGraftModelInterface {
        $primitiveType = $this->mapToPrimitiveType($resolvedTypeName);
        $namespace = TypeNameResolver::extractNamespace($resolvedTypeName);
        $typeName = TypeNameResolver::extractShortName($resolvedTypeName);
        if (
            $isNullable === IsNullable::TRUE->value
            && !str_contains($typeName, SpecialChars::OR)
            && strtolower($typeName) !== Types::NULL
            && $this->shouldAugmentNullableTypeNameWithNullSuffix($primitiveType)
        ) {
            $typeName .= SpecialChars::OR . Types::NULL;
        }
        $assembly = TypeAssemblyResolver::resolve($resolvedTypeName, $primitiveType, $handlers);

        $typeUsageWrapper = new UnifiedGraftModel(
            RuntimeName::PHP,
            UnifiedGraftModelType::TYPE_USAGE
        );

        $command = new UnifiedGraftModel(
            RuntimeName::PHP,
            UnifiedGraftModelType::TYPE_USAGE_PRIMITIVE
        );
        $command = $command->addArgToPayload($isNullable);
        $command = $command->addArgToPayload($namespace);
        $command = $command->addArgToPayload($typeName);
        $command = $command->addArgToPayload($primitiveType);
        $command = $command->addArgToPayload($assembly['assemblyName']);
        $command = $command->addArgToPayload($assembly['assemblyVersion']);

        return $typeUsageWrapper->addArgToPayload($command);
    }

    /**
     * PHP unrestricted / undeclared types: UNKNOWN on UGM with hint "mixed" (cross-runtime GCG → object/any).
     */
    public function buildMixedTypeUsage(Handlers $handlers, int $isNullable = 0): UnifiedGraftModelInterface
    {
        return $this->buildPrimitiveTypeUsage(Types::MIXED, $isNullable, $handlers);
    }

    /**
     * PHPDoc / static-analysis {@code list<T>} → {@code T[]} for TYPE_USAGE_ARRAY (cross-runtime safe).
     * Nested {@code list<list<U>>} adds one bracket level on the element base; depth is expressed as nested TYPE_USAGE_ARRAY nodes (JVM/Node), not {@code string[][]} with a nested ARRAY child.
     * Nullable {@code ?list<T>}, {@code list<T>|null}, and {@code null|list<T>} keep nullability on the resulting bracket type.
     */
    /**
     * @return array{bracketType: string, elementType: string, nestedElementOverrides: list<string>}|null
     */
    private function normalizeListGenericToBracketNotation(string $typeName): ?array
    {
        $trimmed = trim($typeName);
        $containerNullable = false;

        if (str_starts_with($trimmed, SpecialChars::QUESTION_MARK)) {
            $containerNullable = true;
            $trimmed = trim(substr($trimmed, 1));
        }

        if (preg_match('/^' . preg_quote(Types::NULL, '/') . '\s*\|\s*/i', $trimmed) === 1) {
            $containerNullable = true;
            $trimmed = trim((string) preg_replace(
                '/^' . preg_quote(Types::NULL, '/') . '\s*\|\s*/i',
                '',
                $trimmed
            ));
        }

        if (!preg_match('/^list\s*</i', $trimmed)) {
            return null;
        }

        $openBracket = stripos($trimmed, '<');
        if ($openBracket === false) {
            return null;
        }

        $inner = $this->extractBalancedAngleBracketContent($trimmed, $openBracket + 1);
        if ($inner === null) {
            return null;
        }

        $afterClosingBracket = $openBracket + 1 + strlen($inner) + 1;
        $remainder = trim(substr($trimmed, $afterClosingBracket));
        $nullUnionSuffix = $this->extractListNullUnionSuffix($remainder);
        if ($nullUnionSuffix === false) {
            return null;
        }

        $normalizedInner = $this->normalizeListGenericToBracketNotation($inner);
        if (is_array($normalizedInner)) {
            $elementTypeForNode = $normalizedInner['bracketType'];
            [$bracketElementBase] = $this->splitListBracketTypeBase($normalizedInner['bracketType']);
            $nestedElementOverrides = $normalizedInner['nestedElementOverrides'];
            if ($normalizedInner['elementType'] !== $normalizedInner['bracketType']) {
                $nestedElementOverrides[] = $normalizedInner['elementType'];
            } elseif ($nestedElementOverrides !== []) {
                array_unshift($nestedElementOverrides, $normalizedInner['bracketType']);
            }
        } else {
            $elementTypeForNode = trim($inner);
            $bracketElementBase = $this->bracketBaseForListElement($elementTypeForNode);
            $nestedElementOverrides = [];
        }

        $listNullSuffix = $nullUnionSuffix;
        if ($containerNullable && $listNullSuffix === '') {
            $listNullSuffix = SpecialChars::OR . Types::NULL;
        }

        return [
            'bracketType' => $bracketElementBase . SpecialChars::SQUARE_BRACKET . $listNullSuffix,
            'elementType' => $elementTypeForNode,
            'nestedElementOverrides' => $nestedElementOverrides,
        ];
    }

    /**
     * Strips trailing {@code []} and optional {@code |null} from an inner list bracket type (e.g. {@code string[]|null} → base {@code string}).
     *
     * @return array{0: string}
     */
    private function splitListBracketTypeBase(string $bracketType): array
    {
        $base = rtrim($bracketType);
        $base = rtrim(preg_replace('/\|\s*' . preg_quote(Types::NULL, '/') . '$/i', '', $base) ?? $base);
        $base = ltrim(preg_replace('/^' . preg_quote(Types::NULL, '/') . '\s*\|\s*/i', '', $base) ?? $base);

        while (str_ends_with($base, SpecialChars::SQUARE_BRACKET)) {
            $base = substr($base, 0, -strlen(SpecialChars::SQUARE_BRACKET));
        }

        return [$base];
    }

    private function bracketBaseForListElement(string $elementType): string
    {
        $trimmed = trim($elementType);
        if (str_starts_with($trimmed, SpecialChars::QUESTION_MARK)) {
            return trim(substr($trimmed, 1));
        }

        if (str_contains($trimmed, SpecialChars::OR)) {
            $parts = array_map(static fn (string $part): string => trim($part), explode(SpecialChars::OR, $trimmed));
            $nonNull = array_values(array_filter(
                $parts,
                static fn (string $part): bool => strtolower($part) !== Types::NULL
            ));
            if (count($nonNull) === 1) {
                return $nonNull[0];
            }
        }

        return $trimmed;
    }

    /**
     * @return string Allowed suffix (e.g. {@code |null}) or empty string; {@code false} when remainder is invalid.
     */
    private function extractListNullUnionSuffix(string $remainder): string|false
    {
        if ($remainder === '') {
            return '';
        }

        if (preg_match('/^\|\s*' . preg_quote(Types::NULL, '/') . '$/i', $remainder) === 1) {
            return SpecialChars::OR . Types::NULL;
        }

        return false;
    }

    protected function isBracketArrayTypeNotation(string $typeName): bool
    {
        $trimmed = trim($typeName);
        if (str_ends_with($trimmed, SpecialChars::SQUARE_BRACKET)) {
            return true;
        }

        return preg_match('/\[]\s*\|\s*' . preg_quote(Types::NULL, '/') . '$/i', $trimmed) === 1;
    }

    private function extractBalancedAngleBracketContent(string $typeName, int $contentStart): ?string
    {
        $depth = 0;
        $content = '';
        $length = strlen($typeName);

        for ($i = $contentStart; $i < $length; $i++) {
            $char = $typeName[$i];
            if ($char === '<') {
                $depth++;
                $content .= $char;
                continue;
            }
            if ($char === '>') {
                if ($depth === 0) {
                    return $content;
                }
                $depth--;
                $content .= $char;
                continue;
            }
            $content .= $char;
        }

        return null;
    }

    private function shouldAugmentNullableTypeNameWithNullSuffix(int $primitiveType): bool
    {
        return in_array(
            $primitiveType,
            [
                GraftCodePrimitiveTypeMapping::STRING,
                GraftCodePrimitiveTypeMapping::INTEGER,
                GraftCodePrimitiveTypeMapping::BOOLEAN,
                GraftCodePrimitiveTypeMapping::FLOAT,
                GraftCodePrimitiveTypeMapping::DOUBLE,
            ],
            true
        );
    }
}
