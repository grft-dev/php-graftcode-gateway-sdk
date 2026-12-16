<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler\Shared;

use GraftcodeModuleAnalyzer\Core\Handler\{
    BaseHandler,
    Handlers,
    HandlersInterface
};
use GraftcodeModuleAnalyzer\Core\Handler\Shared\CommentDoc\CommentDocUgmFactory;
use GraftcodeProtocol\Enums\UnifiedGraftModelType;
use GraftcodeProtocol\Models\UnifiedGraftModel;
use ReflectionAttribute;

/**
 * Maps PHP 8.4 {@see \Deprecated} attributes to {@see UnifiedGraftModelType::ANNOTATIONS}.
 * PHPDoc {@code @deprecated} stays in COMMENT_DOC only.
 */
final class SharedAnnotationsHandler extends BaseHandler implements HandlersInterface
{
    public static function appendToPayloadIfPresent(
        mixed $analyzedObject,
        UnifiedGraftModel $command,
        Handlers $handlers
    ): UnifiedGraftModel {
        $handler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::ANNOTATIONS->value] ?? null;
        if (!$handler instanceof self) {
            return $command;
        }

        return $handler->appendToPayload($analyzedObject, $command, $handlers);
    }

    public function appendToPayload(
        mixed $analyzedObject,
        UnifiedGraftModel $command,
        Handlers $handlers
    ): UnifiedGraftModel {
        $node = $this->buildAnnotationsNode($analyzedObject);
        return $node === null ? $command : $command->addArgToPayload($node);
    }

    public function generateUnifiedGraftModel(
        mixed $analyzedObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): ?UnifiedGraftModel {
        unset($parentCommand, $handlers);

        return $this->buildAnnotationsNode($analyzedObject);
    }

    public function buildAnnotationsNode(mixed $analyzedObject): ?UnifiedGraftModel
    {
        $payload = $this->tryReadDeprecatedPayload($analyzedObject);
        if ($payload === null) {
            return null;
        }

        $deprecated = CommentDocUgmFactory::node(
            UnifiedGraftModelType::ANNOTATION_DEPRECATED,
            [$payload['message'], $payload['since'], $payload['forRemoval'], $payload['isError']]
        );

        return CommentDocUgmFactory::node(UnifiedGraftModelType::ANNOTATIONS, [$deprecated]);
    }

    /**
     * @return array{message: string, since: string, forRemoval: bool, isError: bool}|null
     */
    private function tryReadDeprecatedPayload(mixed $analyzedObject): ?array
    {
        if (!is_object($analyzedObject) || !method_exists($analyzedObject, 'getAttributes')) {
            return null;
        }

        $attribute = $this->findDeprecatedAttribute($analyzedObject);
        if ($attribute === null) {
            return null;
        }
        $args = $attribute->getArguments();

        $message = '';
        if (array_key_exists('message', $args)) {
            $message = (string) $args['message'];
        } elseif (array_key_exists(0, $args)) {
            $message = (string) $args[0];
        }

        $since = '';
        if (array_key_exists('since', $args)) {
            $since = (string) $args['since'];
        }

        return [
            'message' => $message,
            'since' => $since,
            'forRemoval' => false,
            'isError' => false,
        ];
    }

    public static function isBuiltInDeprecatedAttribute(ReflectionAttribute $attribute): bool
    {
        $name = $attribute->getName();

        return $name === 'Deprecated' || str_ends_with($name, '\\Deprecated');
    }

    private function findDeprecatedAttribute(object $reflectable): ?ReflectionAttribute
    {
        $builtin = $reflectable->getAttributes(\Deprecated::class);
        if ($builtin !== []) {
            return $builtin[0];
        }

        foreach ($reflectable->getAttributes() as $attribute) {
            if (self::isBuiltInDeprecatedAttribute($attribute)) {
                return $attribute;
            }
        }

        return null;
    }
}