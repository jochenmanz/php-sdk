<?php

declare(strict_types=1);

namespace Dapr\Deserialization;

use Dapr\Attributes\FromBody;
use Dapr\Helpers\Hydrator;
use Dapr\Helpers\JsonHelper;
use Invoker\ParameterResolver\ParameterResolver;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionNamedType;

/**
 * Class InvokerParameterResolver
 *
 * Injects FromBody attributes into parameters
 *
 * @package Dapr\Deserialization
 * @codeCoverageIgnore Via integration tests
 */
class InvokerParameterResolver implements ParameterResolver
{
    public function __construct(
        private RequestInterface $request,
    ) {}

    #[\Override]
    public function getParameters(
        ReflectionFunctionAbstract $reflection,
        array $providedParameters,
        array $resolvedParameters,
    ): array {
        $parameters = $reflection->getParameters();

        if ($resolvedParameters !== []) {
            $parameters = array_diff_key($parameters, $resolvedParameters);
        }

        foreach ($parameters as $index => $parameter) {
            if ($parameter->getAttributes(FromBody::class) !== []) {
                $body = JsonHelper::decode($this->request->getBody()->getContents());
                $resolvedParameters[$index] = Hydrator::resolveFromType($parameter->getType(), $body);
            }
        }

        return $resolvedParameters;
    }
}
