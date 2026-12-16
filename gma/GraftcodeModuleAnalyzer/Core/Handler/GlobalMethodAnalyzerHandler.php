<?php

declare(strict_types=1);

namespace GraftcodeModuleAnalyzer\Core\Handler;

use Exception;
use GraftcodeModuleAnalyzer\Core\Handler\Shared\{
    SharedAnnotationsHandler,
    SharedCommentDocHandler,
    SharedMethodCompletionAnalyzerHandler,
    SharedTypeHandler
};
use GraftcodeProtocol\{
    Enums\ModifierType,
    Enums\RuntimeName,
    Enums\UnifiedGraftModelType,
    Models\UnifiedGraftModel
};
use ReflectionFunction;
use Throwable;

final class GlobalMethodAnalyzerHandler extends BaseHandler implements HandlersInterface
{
    /**
     * @throws Exception
     */
    public function generateUnifiedGraftModel(
        mixed $analyzedObject,
        UnifiedGraftModel $parentCommand,
        Handlers $handlers
    ): UnifiedGraftModel {
        if (!is_array($analyzedObject) || !isset($analyzedObject['name'])) {
            throw new Exception('Expected array with name key for global function analysis');
        }

        $functionName = $analyzedObject['name'];
        $parameters = $analyzedObject['params'] ?? [];

        $this->logger->trackVerbose(
            'Generating UnifiedGraftModel for global function: {functionName}',
            ['functionName' => $functionName]
        );

        try {
            $globalMethodCommand = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::GLOBAL_METHOD
            );

            // GLOBAL_METHOD payload structure: STRING:NAME, TYPE_USAGE, ENUM:MODIFIER, PARAMETERS_ARRAY
            $globalMethodCommand = $globalMethodCommand->addArgToPayload(
                $handlers->SHARED_HANDLER[UnifiedGraftModelType::METHOD_NAME->value]
                    ->generateUnifiedGraftModel($functionName, $globalMethodCommand, $handlers)
            );

            $reflection = $this->reflectGlobalFunction($functionName);

            $globalMethodCommand = $globalMethodCommand->addArgToPayload(
                $this->resolveReturnTypeUsage($handlers, $globalMethodCommand, $reflection)
            );

            $globalMethodCommand = $globalMethodCommand->addArgToPayload(ModifierType::PUBLIC->value);

            $parametersArray = $this->resolveParametersArray(
                $parameters,
                $handlers,
                $globalMethodCommand,
                $reflection
            );
            $globalMethodCommand = $globalMethodCommand->addArgToPayload($parametersArray);

            if ($reflection !== null) {
                $globalMethodCommand = SharedMethodCompletionAnalyzerHandler::appendToPayloadIfNeeded(
                    $reflection,
                    $globalMethodCommand
                );

                $globalMethodCommand = SharedCommentDocHandler::appendToPayloadIfPresent(
                    $reflection,
                    $globalMethodCommand,
                    $handlers
                );

                $globalMethodCommand = SharedAnnotationsHandler::appendToPayloadIfPresent(
                    $reflection,
                    $globalMethodCommand,
                    $handlers
                );
            }

            $this->logger->trackVerbose(
                'Successfully generated UnifiedGraftModel for global function: {functionName}',
                ['functionName' => $functionName]
            );

            return $globalMethodCommand;

        } catch (Exception $e) {
            $this->logger->trackError(
                'Failed to generate UnifiedGraftModel for global function: {functionName}, error: {error}',
                ['functionName' => $functionName, 'error' => $e->getMessage()]
            );
            throw $e;
        }
    }

    /**
     * @param list<string> $parameters
     *
     * @throws Exception
     */
    private function resolveParametersArray(
        array $parameters,
        Handlers $handlers,
        UnifiedGraftModel $parentCommand,
        ?ReflectionFunction $reflection
    ): UnifiedGraftModel {
        if ($reflection !== null) {
            return $handlers->SHARED_HANDLER[UnifiedGraftModelType::PARAMETERS_ARRAY->value]
                ->generateUnifiedGraftModel($reflection, $parentCommand, $handlers);
        }

        if ($parameters === []) {
            return new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::PARAMETERS_ARRAY
            );
        }

        return $this->buildParametersArray($parameters, $handlers);
    }

    /**
     * Fallback when the global function is not reflectable: PARAMETER payload is TYPE_USAGE, STRING:NAME.
     *
     * @param list<string> $parameters
     *
     * @throws Exception
     */
    private function buildParametersArray(array $parameters, Handlers $handlers): UnifiedGraftModel
    {
        $parametersArray = new UnifiedGraftModel(
            RuntimeName::PHP,
            UnifiedGraftModelType::PARAMETERS_ARRAY
        );

        foreach ($parameters as $paramName) {
            $parameter = new UnifiedGraftModel(
                RuntimeName::PHP,
                UnifiedGraftModelType::PARAMETER,
            );

            $parameter = $parameter->addArgToPayload($this->getParameterType($handlers));
            $parameter = $parameter->addArgToPayload($paramName);

            $parametersArray = $parametersArray->addArgToPayload($parameter);
        }

        return $parametersArray;
    }

    /**
     * @throws Exception
     */
    private function resolveReturnTypeUsage(
        Handlers $handlers,
        UnifiedGraftModel $parentCommand,
        ?ReflectionFunction $reflection
    ): UnifiedGraftModel {
        if ($reflection === null) {
            return $this->mixedTypeUsage($handlers);
        }

        $returnType = $reflection->getReturnType();
        if ($returnType === null) {
            return $this->mixedTypeUsage($handlers);
        }

        $typeHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE->value];

        return $typeHandler->generateUnifiedGraftModel(
            $returnType,
            $parentCommand,
            $handlers
        );
    }

    /**
     * @throws Exception
     */
    private function getParameterType(Handlers $handlers): UnifiedGraftModel
    {
        return $this->mixedTypeUsage($handlers);
    }

    /**
     * Resolve a global function name to a ReflectionFunction for CommentDoc
     * extraction. Returns NULL when the function cannot be reflected (e.g.,
     * not yet defined / in a namespace not autoloadable).
     */
    private function reflectGlobalFunction(string $functionName): ?ReflectionFunction
    {
        if ($functionName === '' || !function_exists($functionName)) {
            return null;
        }
        try {
            return new ReflectionFunction($functionName);
        } catch (Throwable $e) {
            $this->logger->trackVerbose(
                'Could not reflect global function {name}: {reason}',
                ['name' => $functionName, 'reason' => $e->getMessage()]
            );
            return null;
        }
    }

    /**
     * @throws Exception
     */
    private function mixedTypeUsage(Handlers $handlers): UnifiedGraftModel
    {
        $typeHandler = $handlers->SHARED_HANDLER[UnifiedGraftModelType::TYPE_USAGE->value];
        if (!$typeHandler instanceof SharedTypeHandler) {
            $typeHandler = new SharedTypeHandler();
        }

        /** @var UnifiedGraftModel */
        return $typeHandler->buildMixedTypeUsage($handlers);
    }
}