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

        $reflection = new \ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            throw new \InvalidArgumentException(sprintf('Class %s cannot be hydrated.', $className));
        }

        $constructor = $reflection->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfParameters() > 0) {
            $arguments = [];
            foreach ($constructor->getParameters() as $parameter) {
                if (array_key_exists($parameter->getName(), $data)) {
                    $arguments[] = self::resolveFromParameter($parameter, $data[$parameter->getName()]);
                } elseif ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                } else {
                    throw new \InvalidArgumentException(sprintf(
                        'Missing value for %s::$%s.',
                        $className,
                        $parameter->getName(),
                    ));
                }
            }

            return $reflection->newInstanceArgs($arguments);
        }

        $object = $reflection->newInstance();
        if ($object instanceof \stdClass) {
            foreach ($data as $key => $value) {
                $object->{$key} = $value;
            }
            return $object;
        }
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isReadOnly() || !array_key_exists($property->getName(), $data)) {
                continue;
            }
            $property->setValue($object, self::resolveFromProperty($property, $data[$property->getName()]));
        }

        return $object;
    }

    public static function resolveFromParameter(ReflectionParameter $parameter, mixed $data): mixed
    {
        $type = $parameter->getType();

        if (!($type instanceof ReflectionNamedType) || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) && !interface_exists($className)) {
            return $data;
        }

        return self::resolveClassValue($className, $data);
    }

    public static function resolveFromProperty(ReflectionProperty $property, mixed $data): mixed
    {
        $type = $property->getType();

        if (!($type instanceof ReflectionNamedType) || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) && !interface_exists($className)) {
            return $data;
        }

        return self::resolveClassValue($className, $data);
    }

    private static function resolveClassValue(string $className, mixed $data): mixed
    {
        if ($data === null) {
            return null;
        }
        if (is_a($className, \DateTimeInterface::class, true) && is_string($data)) {
            return $className === \DateTime::class
                ? new \DateTime($data)
                : new \DateTimeImmutable($data);
        }
        if (is_a($className, \DateInterval::class, true) && is_string($data)) {
            return new \DateInterval($data);
        }
        if ($data instanceof $className) {
            return $data;
        }
        if (is_array($data)) {
            if (is_a($className, \DateTimeInterface::class, true) && isset($data['date'])) {
                return self::resolveClassValue($className, $data['date']);
            }
            return self::hydrateFromArray($className, $data);
        }

        throw new \InvalidArgumentException(sprintf(
            'Cannot hydrate %s from %s.',
            $className,
            get_debug_type($data),
        ));
    }
}
