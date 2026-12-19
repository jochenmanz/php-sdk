<?php

declare(strict_types=1);

namespace Dapr\Actors;

use Dapr\Exceptions\ObjectCreationFailed;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Dependencies are not autowired recursively; register the services actors and states need.
 */
class ConstructorObjectFactory implements ObjectFactory
{
    /**
     * @param array<string, object> $services
     */
    public function __construct(
        private readonly array $services = [],
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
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

    protected function lookup(string $type): ?object
    {
        return $this->services[$type] ?? null;
    }

    private function findService(ReflectionParameter $parameter): ?object
    {
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return $this->lookup($type->getName());
    }
}
