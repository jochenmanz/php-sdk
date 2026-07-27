<?php

declare(strict_types=1);

namespace Dapr\Deserialization;

use Dapr\Attributes\FromBody;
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
                $body = json_decode($this->request->getBody()->getContents(), true, 512, JSON_THROW_ON_ERROR);
                $resolvedParameters[$index] = $this->resolveFromType($parameter->getType(), $body);
            }
        }

        return $resolvedParameters;
    }

    /**
     * @param ReflectionNamedType|null $type
     * @param mixed $data
     * @return mixed
     */
    private function resolveFromType(?ReflectionNamedType $type, mixed $data): mixed
    {
        if ($type === null || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className)) {
            return $data;
        }

        if (!is_array($data)) {
            return $data;
        }

        if (method_exists($className, 'fromArray')) {
            return $className::fromArray($data);
        }

        $obj = (new ReflectionClass($className))->newInstanceWithoutConstructor();

        foreach ($data as $propName => $propValue) {
            if (property_exists($obj, $propName)) {
                $obj->$propName = $propValue;
            }
        }

        return $obj;
    }
}
