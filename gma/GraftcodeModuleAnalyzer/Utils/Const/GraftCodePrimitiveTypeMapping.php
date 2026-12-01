<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Utils\Const;

use GraftcodeProtocol\Enums\GraftCodePrimitiveType;

final readonly class GraftCodePrimitiveTypeMapping
{
    public const int STRING = GraftCodePrimitiveType::STRING->value;
    public const int INTEGER = GraftCodePrimitiveType::INTEGER->value;
    public const int BOOLEAN = GraftCodePrimitiveType::BOOLEAN->value;
    public const int FLOAT = GraftCodePrimitiveType::FLOAT->value;
    /** PHP {@code double} alias uses FLOAT for cross-runtime GCG surface. */
    public const int DOUBLE = GraftCodePrimitiveType::FLOAT->value;
    /** Standalone {@code null} type → UNKNOWN (protocol NULL primitive deprecated in TYPE_USAGE). */
    public const int NULL = GraftCodePrimitiveType::UNKNOWN->value;
    public const int RESOURCE = GraftCodePrimitiveType::UNKNOWN->value;
    public const int CHAR = GraftCodePrimitiveType::CHAR->value;
    public const int LONG = GraftCodePrimitiveType::LONG->value;
    /** Cross-runtime: bare {@code array} is emitted as TYPE_USAGE_ARRAY, not GRAFT_MODEL. */
    public const int ARRAY = GraftCodePrimitiveType::UNKNOWN->value;
    /** User-defined class / enum reference in UGM. */
    public const int GRAFT_TYPE = GraftCodePrimitiveType::GRAFT_MODEL->value;
    /** PHP {@code object} builtin maps to UNKNOWN; do not use for class references (use GRAFT_TYPE). */
    public const int OBJECT = GraftCodePrimitiveType::UNKNOWN->value;
    public const int CALLABLE = GraftCodePrimitiveType::DELEGATE->value;
    public const int ITERABLE = GraftCodePrimitiveType::UNKNOWN->value;
    /** Literal {@code self} before FQCN resolve; resolved class uses GRAFT_TYPE. */
    public const int SELF = GraftCodePrimitiveType::UNKNOWN->value;
    public const int MIXED = GraftCodePrimitiveType::UNKNOWN->value;
    public const int NEVER = GraftCodePrimitiveType::UNKNOWN->value;
    public const int PARENT = GraftCodePrimitiveType::UNKNOWN->value;
    /** Literal {@code static} before FQCN resolve; resolved class uses GRAFT_TYPE. */
    public const int STATIC = GraftCodePrimitiveType::UNKNOWN->value;
    public const int UNSIGNED_INTEGER = GraftCodePrimitiveType::UNSIGNED_INTEGER->value;
    public const int UNSIGNED_LONG_LONG = GraftCodePrimitiveType::UNSIGNED_LONG_LONG->value;
    public const int CLOSURE = GraftCodePrimitiveType::DELEGATE->value;
    public const int UNKNOWN = GraftCodePrimitiveType::UNKNOWN->value;

    public static function fromString(string $type): ?int
    {
        return match (strtolower($type)) {
            Types::STRING => self::STRING,
            Types::INT, 'integer' => self::INTEGER,
            Types::BOOL, 'boolean' => self::BOOLEAN,
            Types::FLOAT => self::FLOAT,
            'double' => self::DOUBLE,
            Types::NULL => self::NULL,
            'resource' => self::RESOURCE,
            'char' => self::CHAR,
            'long' => self::LONG,
            Types::ARRAY => self::ARRAY,
            'object' => self::UNKNOWN,
            Types::CALLABLE => self::CALLABLE,
            'iterable' => self::ITERABLE,
            Types::SELF => self::SELF,
            Types::MIXED => self::MIXED,
            'never' => self::NEVER,
            Types::PARENT => self::PARENT,
            Types::STATIC => self::STATIC,
            'true', 'false' => self::BOOLEAN,
            'unsigned_integer' => self::UNSIGNED_INTEGER,
            'unsigned_long_long' => self::UNSIGNED_LONG_LONG,
            Types::CLOSURE => self::CLOSURE,
            Types::ITERATOR, Types::GENERATOR => self::UNKNOWN,
            default => null,
        };
    }
}
