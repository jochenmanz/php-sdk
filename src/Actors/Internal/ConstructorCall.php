<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Closure;
use Dapr\Exceptions\ObjectCreationFailed;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Creates objects from given arguments, and from services for the parameters that are left.
 *
 * @internal
 */
final readonly class ConstructorCall
{
    /**
     * @param Closure(string): ?object $lookup finds the service of a class or interface
     */
    public function __construct(
        private Closure $lookup,
    ) {}

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<string, mixed> $parameters by parameter name
     *
     * @return T
     *
     * @throws ObjectCreationFailed when the class is not instantiable, or a required parameter has no value
     */
    public function make(string $class, array $parameters): object
    {
        if (!class_exists($class)) {
            throw new ObjectCreationFailed("Cannot create '{$class}': class does not exist");
        }

        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            throw new ObjectCreationFailed("Cannot create '{$class}': class is not instantiable");
        }

        $arguments = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isVariadic()) {
                continue;
            }

            $name = $parameter->getName();
            if (array_key_exists($name, $parameters)) {
                $arguments[$name] = $parameters[$name];
                continue;
            }

            $service = $this->findService($parameter);
            if ($service !== null) {
                $arguments[$name] = $service;
                continue;
            }

            if (!$parameter->isDefaultValueAvailable()) {
                throw new ObjectCreationFailed("Cannot create '{$class}': no value or service for parameter \${$name}");
            }
        }

        // @mago-expect analysis:invalid-return-statement,unknown-class-instantiation — the analyzer cannot link class-string<T> to `new`
        return new $class(...$arguments);
    }

    private function findService(ReflectionParameter $parameter): ?object
    {
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return ($this->lookup)($type->getName());
    }
}
