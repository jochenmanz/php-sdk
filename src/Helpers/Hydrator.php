<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;

// @mago-expect lint:cyclomatic-complexity — hydration centralizes reflection and scalar/date dispatch to preserve one conversion contract
// @mago-expect lint:kan-defect — branches implement distinct supported hydration forms; splitting would obscure the shared conversion contract
class Hydrator
{
    /** @template T of object
     * @param class-string<T> $className
     */
    public static function hydrateFromArray(string $className, array $data): object
    {
        if (method_exists($className, 'fromArray')) {
            // @mago-expect analysis:mixed-assignment — dynamic fromArray return is checked immediately below
            $hydrated = $className::fromArray($data);
            if (!is_object($hydrated)) {
                throw new \TypeError(sprintf('%s::fromArray() must return an object.', $className));
            }

            return $hydrated;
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
                    continue;
                }
                if ($parameter->isDefaultValueAvailable()) {
                    $arguments[] = $parameter->getDefaultValue();
                    continue;
                }

                throw new \InvalidArgumentException(sprintf(
                    'Missing value for %s::$%s.',
                    $className,
                    $parameter->getName(),
                ));
            }

            $object = $reflection->newInstanceArgs($arguments);

            // @mago-expect lint:no-else-clause — both constructor branches converge on the same property hydration pass
        } else {
            $object = $reflection->newInstance();
        }
        if ($object === null) {
            throw new \TypeError(sprintf('Could not create an instance of %s.', $className));
        }
        if ($object instanceof \stdClass) {
            // @mago-expect analysis:string-member-selector — hydrate arbitrary keys as stdClass dynamic properties
            foreach (array_keys($data) as $key) {
                $object->{(string) $key} = $data[$key];
            }
            return $object;
        }
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if (in_array($property->getName(), $constructorProperties, true)) {
                continue;
            }
            if ($property->isReadOnly() && $property->isInitialized($object)) {
                continue;
            }
            if (!array_key_exists($property->getName(), $data)) {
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
        if (in_array(
            $type,
            ['array', 'mixed', 'string', 'int', 'integer', 'float', 'double', 'bool', 'boolean', 'object', 'null'],
            true,
        )) {
            return $data;
        }
        if (!class_exists($type) && !interface_exists($type)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown hydration target %s; use an existing class or a scalar/array selector.',
                $type,
            ));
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
            $match = [];
            if (preg_match('/(\d+)\.(\d{1,6})S$/D', $duration, $match) === 1) {
                $fraction = (int) $match[2] / (10 ** strlen($match[2]));
                $duration = substr($duration, 0, -strlen($match[0])) . $match[1] . 'S';
            }
            $interval = new \DateInterval($duration);
            $intervalValues = get_object_vars($interval);
            $intervalValues['f'] = $fraction;
            $intervalValues['invert'] = $negative ? 1 : 0;
            $interval->__unserialize($intervalValues);
            return $interval;
        }
        if ($data instanceof $className) {
            return $data;
        }
        if (is_array($data)) {
            if (
                is_a($className, \DateTimeInterface::class, true)
                && array_key_exists('date', $data)
                && $data['date'] !== null
            ) {
                return self::resolveClassValue($className, $data['date']);
            }
            // @mago-expect analysis:possibly-invalid-argument — class_exists/interface_exists above validate the dynamic class name
            return self::hydrateFromArray($className, $data);
        }

        throw new \InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $className, get_debug_type($data)));
    }
}
