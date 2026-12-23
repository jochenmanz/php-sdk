<?php

declare(strict_types=1);

namespace Dapr\Helpers;

use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

// @mago-expect lint:cyclomatic-complexity — hydration centralizes reflection and scalar/date dispatch to preserve one conversion contract
// @mago-expect lint:too-many-methods — one small method per supported hydration form keeps each branch readable
// @mago-expect lint:kan-defect — branches implement distinct supported hydration forms; splitting would obscure the shared conversion contract
/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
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
        $object = $reflection->newInstanceArgs(self::constructorArguments($className, $constructor, $data));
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
        self::assignPublicProperties($reflection, $object, $constructor, $data);

        return $object;
    }

    /**
     * @template T of object
     *
     * @param \ReflectionClass<T> $reflection
     * @param T $object
     * @param array<array-key, mixed> $data
     */
    private static function assignPublicProperties(
        \ReflectionClass $reflection,
        object $object,
        ?\ReflectionMethod $constructor,
        array $data,
    ): void {
        $constructorProperties = array_map(
            static fn(ReflectionParameter $parameter): string => $parameter->getName(),
            $constructor?->getParameters() ?? [],
        );
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            $assignable =
                !$property->isStatic()
                && !in_array($name, $constructorProperties, true)
                && !($property->isReadOnly() && $property->isInitialized($object))
                && array_key_exists($name, $data);
            if ($assignable) {
                $property->setValue($object, self::resolveFromProperty($property, $data[$name]));
            }
        }
    }

    /**
     * @param class-string $className
     * @param array<array-key, mixed> $data
     * @return list<mixed>
     */
    private static function constructorArguments(string $className, ?\ReflectionMethod $constructor, array $data): array
    {
        if ($constructor === null) {
            return [];
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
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

        return $arguments;
    }

    public static function resolveFromParameter(ReflectionParameter $parameter, mixed $data): mixed
    {
        return self::resolveFromType($parameter->getType(), $data);
    }

    public static function resolveFromProperty(ReflectionProperty $property, mixed $data): mixed
    {
        return self::resolveFromType($property->getType(), $data);
    }

    /**
     * Only a single named class or interface type is hydrated; builtin, union and unknown types pass `$data` through.
     */
    private static function resolveFromType(?ReflectionType $type, mixed $data): mixed
    {
        if (!$type instanceof ReflectionNamedType) {
            return $data;
        }
        if ($type->isBuiltin()) {
            // PHP would cut 1.5 down to 1, with no more than a deprecation notice
            return $type->getName() === 'int' && is_numeric($data) && fmod((float) $data, 1.0) !== 0.0
                ? throw new \InvalidArgumentException("{$data} is not an integer.")
                : $data;
        }

        $className = $type->getName();

        if (!class_exists($className) && !interface_exists($className)) {
            return $data;
        }

        return self::resolveClassValue($className, $data);
    }

    public static function hydrate(string $type, mixed $data): mixed
    {
        // JSON writes a whole float such as 10.0 as 10: a float target gets it back as a float
        if (in_array($type, ['float', 'double'], true) && is_int($data)) {
            return (float) $data;
        }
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
            return self::hydrateDate($className, $data);
        }
        if (is_a($className, \DateInterval::class, true) && is_string($data)) {
            return IntervalHelper::fromIso8601($data);
        }
        if ($data instanceof $className) {
            return $data;
        }
        if ((is_int($data) || is_string($data)) && is_subclass_of($className, \BackedEnum::class)) {
            return self::hydrateBackedEnum($className, $data);
        }
        if (is_array($data)) {
            if (
                is_a($className, \DateTimeInterface::class, true)
                && array_key_exists('date', $data)
                && $data['date'] !== null
            ) {
                return self::hydrateDateArray($className, $data);
            }
            // @mago-expect analysis:possibly-invalid-argument — class_exists/interface_exists above validate the dynamic class name
            return self::hydrateFromArray($className, $data);
        }

        throw new \InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $className, get_debug_type($data)));
    }

    /**
     * @param class-string<\DateTimeInterface> $className
     * @param array<array-key, mixed> $data
     */
    private static function hydrateDateArray(string $className, array $data): mixed
    {
        if (is_string($data['date']) && is_string($data['timezone'] ?? null)) {
            $date = new \DateTimeImmutable($data['date'], new \DateTimeZone($data['timezone']));
            return self::hydrateDate($className, $date->format('x-m-d H:i:s.u e'));
        }
        return self::resolveClassValue($className, $data['date']);
    }

    /** @param class-string<\BackedEnum> $className */
    private static function hydrateBackedEnum(string $className, int|string $value): \BackedEnum
    {
        $enum = new \ReflectionEnum($className);
        foreach ($enum->getCases() as $reflection) {
            $case = $reflection->getValue();
            if ($case instanceof \BackedEnum && $case->value === $value) {
                return $case;
            }
        }

        throw new \InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $className, get_debug_type($value)));
    }

    /** @param class-string<\DateTimeInterface> $className */
    private static function hydrateDate(string $className, string $value): \DateTimeInterface
    {
        if (!class_exists($className)) {
            return new \DateTimeImmutable($value);
        }

        $reflection = new \ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            throw new \InvalidArgumentException(sprintf('Class %s cannot be hydrated.', $className));
        }

        return (
            $reflection->newInstanceArgs([$value]) ?? throw new \TypeError(sprintf(
                'Could not create an instance of %s.',
                $className,
            ))
        );
    }
}
