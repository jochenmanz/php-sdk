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
        $constructorProperties = [];
        if ($constructor !== null && $constructor->getNumberOfParameters() > 0) {
            $arguments = [];
            foreach ($constructor->getParameters() as $parameter) {
                $constructorProperties[] = $parameter->getName();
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

            $object = $reflection->newInstanceArgs($arguments);
        } else {
            $object = $reflection->newInstance();
        }

        if ($object instanceof \stdClass) {
            foreach ($data as $key => $value) {
                $object->{$key} = $value;
            }
            return $object;
        }
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if (
                $property->isStatic()
                || in_array($property->getName(), $constructorProperties, true)
                || $property->isReadOnly() && $property->isInitialized($object)
                || !array_key_exists($property->getName(), $data)
            ) {
                continue;
            }
            $property->setValue($object, self::resolveFromProperty($property, $data[$property->getName()]));
        }

        return $object;
    }

    public static function resolveFromParameter(ReflectionParameter $parameter, mixed $data): mixed
    {
        $type = $parameter->getType();

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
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

        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return $data;
        }

        $className = $type->getName();

        if (!class_exists($className) && !interface_exists($className)) {
            return $data;
        }

        return self::resolveClassValue($className, $data);
    }

    public static function hydrate(string $type, mixed $data): mixed
    {
        if (!class_exists($type) && !interface_exists($type)) {
            return $data;
        }
        return self::resolveClassValue($type, $data);
    }

    private static function resolveClassValue(string $className, mixed $data): mixed
    {
        if ($data === null) {
            return null;
        }
        if (is_a($className, \DateTimeInterface::class, true) && is_string($data)) {
            return $className === \DateTime::class ? new \DateTime($data) : new \DateTimeImmutable($data);
        }
        if (is_a($className, \DateInterval::class, true) && is_string($data)) {
            $negative = str_starts_with($data, '-');
            $duration = $negative ? substr($data, 1) : $data;
            $fraction = 0.0;
            if (preg_match('/(\d+)\.(\d{1,6})S$/D', $duration, $match) === 1) {
                $fraction = (float) ('0.' . $match[2]);
                $duration = substr($duration, 0, -strlen($match[0])) . $match[1] . 'S';
            }
            $interval = new \DateInterval($duration);
            $interval->f = $fraction;
            $interval->invert = $negative ? 1 : 0;
            return $interval;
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

        throw new \InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $className, get_debug_type($data)));
    }
}
