<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use PropertyHookType;
use ReflectionClass;
use ReflectionProperty;

/**
 * A state object declares its keys as public instance properties.
 *
 * @internal
 */
final class DeclaredProperties
{
    /**
     * Returns names of declared properties holding values other than their declared defaults. Typed properties without
     * defaults count once initialized.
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
