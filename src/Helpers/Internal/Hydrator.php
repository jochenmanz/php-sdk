<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use Dapr\State\Internal\DeclaredProperties;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

// @mago-expect lint:cyclomatic-complexity — centralizes reflection and scalar/date dispatch to preserve one conversion contract
// @mago-expect lint:too-many-methods — one method per supported hydration form keeps each branch readable
// @mago-expect lint:kan-defect — branches cover distinct hydration forms; splitting would obscure the shared conversion contract
/**
 * @internal used by the SDK's own handlers; not part of the public API
 */
final class Hydrator
{
    /** @template T of object
     * @param class-string<T> $className
     */
    public static function hydrateFromArray(string $className, array $data): object
    {
        if (method_exists($className, 'fromArray')) {
            // @mago-expect analysis:mixed-assignment — dynamic fromArray return is checked immediately below
            $hydrated = $className::fromArray($data);
            if (!$hydrated instanceof $className) {
                throw new \TypeError(sprintf('%s::fromArray() must return an instance of its class.', $className));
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
        foreach (DeclaredProperties::of($reflection) as $property) {
            $name = $property->getName();
            $assignable =
                DeclaredProperties::isWritable($property)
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
            return $type->getName() === 'int' ? RawValue::wholeNumber($data) : $data;
        }

        $className = $type->getName();

        if (!class_exists($className) && !interface_exists($className)) {
            return $data;
        }

        return self::resolveClassValue($className, $data);
    }

    /**
     * Converts decoded JSON to the type that an `$as` parameter names. `null` stays `null`.
     *
     * @throws \InvalidArgumentException when the value does not fit the type, so callers can promise it
     */
    public static function hydrate(string $type, mixed $data): mixed
    {
        return match ($type) {
            'mixed', 'object', 'null' => $data,
            'array' => $data === null || is_array($data) ? $data : throw self::mismatch($type, $data),
            'string' => RawValue::convert('string', $data),
            'int', 'integer' => RawValue::convert('int', $data),
            'float', 'double' => RawValue::convert('float', $data),
            'bool', 'boolean' => RawValue::convert('bool', $data),
            default => class_exists($type) || interface_exists($type)
                ? self::hydrateClass(ltrim($type, '\\'), $data)
                : throw new \InvalidArgumentException(sprintf(
                    'Unknown hydration target %s; use an existing class or a scalar/array selector.',
                    $type,
                )),
        };
    }

    private static function hydrateClass(string $className, mixed $data): mixed
    {
        // @mago-expect analysis:avoid-catching-error — a constructor or property of another type raises a TypeError
        // @mago-expect analysis:avoid-catching-error — and an unusable timezone name a ValueError
        try {
            return self::resolveClassValue($className, $data);
        } catch (\TypeError|\ValueError|\DateException $mismatch) {
            throw new \InvalidArgumentException(
                "Cannot hydrate {$className}: {$mismatch->getMessage()}",
                previous: $mismatch,
            );
        }
    }

    private static function resolveClassValue(string $className, mixed $data): mixed
    {
        return match (true) {
            $data === null, $data instanceof $className => $data,
            is_int($data), is_string($data) => self::hydrateScalar($className, $data),
            is_array($data) => self::hydrateArray($className, $data),
            default => throw self::mismatch($className, $data),
        };
    }

    private static function hydrateScalar(string $className, int|string $data): object
    {
        return match (true) {
            is_string($data) && is_a($className, \DateTimeInterface::class, true) => DateValue::parse(
                $className,
                $data,
            ),
            is_string($data) && $className === \DateInterval::class => Iso8601Interval::parse($data),
            is_subclass_of($className, \BackedEnum::class) => self::hydrateBackedEnum($className, $data),
            default => throw self::mismatch($className, $data),
        };
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function hydrateArray(string $className, array $data): mixed
    {
        if (is_a($className, \DateTimeInterface::class, true)) {
            return self::resolveClassValue($className, DateValue::fromExport($data));
        }

        // @mago-expect analysis:possibly-invalid-argument — the callers have checked that the class or interface exists
        return self::hydrateFromArray($className, $data);
    }

    /** @param class-string<\BackedEnum> $className */
    private static function hydrateBackedEnum(string $className, int|string $value): \BackedEnum
    {
        foreach (new \ReflectionEnum($className)->getCases() as $reflection) {
            $case = $reflection->getValue();
            if ($case instanceof \BackedEnum && $case->value === $value) {
                return $case;
            }
        }

        throw self::mismatch($className, $value);
    }

    private static function mismatch(string $className, mixed $data): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf('Cannot hydrate %s from %s.', $className, get_debug_type($data)));
    }
}
