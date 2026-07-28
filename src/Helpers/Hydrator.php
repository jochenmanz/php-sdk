<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;

class Hydrator
{
    public static function hydrateFromArray(string $className, array $data): object
    {
        if (method_exists($className, 'fromArray')) {
            return $className::fromArray($data);
        }

        throw new \InvalidArgumentException(
            sprintf('Class %s must implement a static fromArray() method to be hydrated.', $className),
        );
    }

    public static function resolveFromParameter(ReflectionParameter $parameter, mixed $data): mixed
    {
        $type = $parameter->getType();

        if (!($type instanceof ReflectionNamedType) || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) || !is_array($data)) {
            return $data;
        }

        return self::hydrateFromArray($className, $data);
    }

    public static function resolveFromProperty(ReflectionProperty $property, mixed $data): mixed
    {
        $type = $property->getType();

        if (!($type instanceof ReflectionNamedType) || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) || !is_array($data)) {
            return $data;
        }

        return self::hydrateFromArray($className, $data);
    }
}
