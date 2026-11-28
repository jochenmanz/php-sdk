<?php

declare(strict_types=1);

namespace Dapr\State\Internal;

use ReflectionClass;
use ReflectionProperty;

/**
 * A state object declares its keys as public properties. To intercept reads and writes it unsets them, so the magic
 * accessors run instead. Until that happens the properties are plain memory.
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
     * Names of declared properties that hold something other than their declared default, that is, that were written
     * while the object was still plain memory. A typed property without a default counts once it is initialized.
     *
     * @param ReflectionClass $reflection
     * @return list<string>
     */
    public static function written(object $state, ReflectionClass $reflection): array
    {
        $names = [];
        foreach (self::of($reflection) as $property) {
            if (!$property->isInitialized($state)) {
                continue;
            }

            // @mago-expect analysis:mixed-assignment — a declared default has any type; a property with none never equals the marker
            $default = $property->hasDefaultValue() ? $property->getDefaultValue() : new \stdClass();
            if ($property->getValue($state) === $default) {
                continue;
            }

            $names[] = $property->getName();
        }

        return $names;
    }

    /**
     * Puts every initialized declared property back to its declared default, or leaves it uninitialized when it has
     * none: the state an object that was never written is in. A load that failed halfway has assigned some properties.
     *
     * @param ReflectionClass $reflection
     */
    public static function restoreDefaults(object $state, ReflectionClass $reflection): void
    {
        foreach (self::of($reflection) as $property) {
            if (!$property->isInitialized($state)) {
                continue;
            }

            if ($property->hasDefaultValue()) {
                $property->setValue($state, $property->getDefaultValue());

                continue;
            }

            // @mago-expect analysis:string-member-selector — unset the reflected public property to leave it uninitialized
            // @mago-expect analysis:ambiguous-object-property-access — the state class is only known at runtime
            unset($state->{$property->getName()});
        }
    }

    /**
     * The declared default of every property that has one, by property name.
     *
     * @param ReflectionClass $reflection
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
     * Returns the values of the properties that hold one by property name, and unsets every declared property so the
     * magic accessors run. That includes a typed property without a default that nothing assigned: PHP does not call
     * `__set` for it until it is unset, so a write to it would be plain memory again.
     *
     * Unsetting a property that is already unset runs the magic `__unset`, so the caller must ignore it meanwhile.
     *
     * @param ReflectionClass $reflection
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
            // @mago-expect analysis:ambiguous-object-property-access — the state class is only known at runtime
            unset($state->{$property->getName()});
        }

        return $values;
    }

    /**
     * @param ReflectionClass $reflection
     * @return list<ReflectionProperty>
     */
    private static function of(ReflectionClass $reflection): array
    {
        return array_values(array_filter(
            $reflection->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn(ReflectionProperty $property): bool => !$property->isStatic(),
        ));
    }
}
