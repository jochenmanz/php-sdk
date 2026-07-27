<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use ReflectionClass;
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

        $obj = (new ReflectionClass($className))->newInstanceWithoutConstructor();

        foreach ($data as $propName => $propValue) {
            if (property_exists($obj, $propName)) {
                $obj->$propName = $propValue;
            }
        }

        return $obj;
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
