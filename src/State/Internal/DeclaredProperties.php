<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use PropertyHookType;
use ReflectionClass;
use ReflectionProperty;

/**
 * A state object declares its keys as public instance properties. Once initialized, those properties are unset so
 * magic accessors intercept reads and writes; beforehand, they are plain PHP properties.
 *
 * @internal
 */
final class DeclaredProperties
{
    /** @param ReflectionClass $reflection */
    public static function includes(ReflectionClass $reflection, string $name): bool
    {
        if (!$reflection->hasProperty($name)) {
            return false;
        }

        $property = $reflection->getProperty($name);

        return $property->isPublic() && !$property->isStatic();
    }

    /**
     * Returns names of declared properties holding values other than their declared defaults—i.e., assigned before
     * magic accessors were enabled. Typed properties without defaults count once initialized.
     *
     * @return list<string>
     */
    public static function written(object $state, ReflectionClass $reflection): array
    {
        $names = [];
        foreach (self::of($reflection) as $property) {
            // The getter of a computed property may need values that a new object does not have yet.
            if ($property->isVirtual() || !$property->isInitialized($state)) {
                continue;
            }

            // @mago-expect analysis:mixed-assignment — defaults have arbitrary types; uninitialized properties never match the sentinel object
            $default = $property->hasDefaultValue() ? $property->getDefaultValue() : new \stdClass();
            if ($property->getRawValue($state) === $default) {
                continue;
            }

            $names[] = $property->getName();
        }

        return $names;
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(ReflectionClass $reflection): array
    {
        $defaults = [];
        foreach (self::of($reflection) as $property) {
            if (!$property->hasDefaultValue()) {
                continue;
            }

            $defaults[$property->getName()] = $property->getDefaultValue();
        }

        return $defaults;
    }

    /**
     * Extracts initialized property values by name and unsets every declared property so magic accessors intercept
     * subsequent access—including uninitialized typed properties without defaults, which otherwise bypass `__set()`.
     *
     * Unsetting an already-unset property invokes `__unset()`, so the caller must suppress it during this call.
     *
     * @return array<string, mixed>
     */
    public static function take(object $state, ReflectionClass $reflection): array
    {
        $values = [];
        foreach (self::of($reflection) as $property) {
            if ($property->isInitialized($state)) {
                $values[$property->getName()] = $property->getValue($state);
            }

            // @mago-expect analysis:string-member-selector — unset the reflected public property to enable magic access
            // @mago-expect analysis:ambiguous-object-property-access — the state class is known only at runtime
            unset($state->{$property->getName()});
        }

        return $values;
    }

    /** False for a computed property: it is part of the JSON of its object, but there is nothing to write to. */
    public static function isWritable(ReflectionProperty $property): bool
    {
        return !$property->isVirtual() || $property->hasHook(PropertyHookType::Set);
    }

    /**
     * @return list<ReflectionProperty>
     */
    public static function of(ReflectionClass $reflection): array
    {
        return array_values(array_filter(
            $reflection->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn(ReflectionProperty $property): bool => !$property->isStatic(),
        ));
    }
}
