<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\State\Internal\DeclaredProperties;
use InvalidArgumentException;
use ReflectionClass;

/**
 * The public properties of a state class, which are the keys of its state.
 *
 * @internal
 */
final class StateProperties
{
    private function __construct() {}

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     *
     * @throws InvalidArgumentException when the constructor needs arguments
     */
    public static function newObject(string $class): object
    {
        $reflection = new ReflectionClass($class);
        if (
            !$reflection->isInstantiable()
            || ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0
        ) {
            throw new InvalidArgumentException(
                "State class {$class} must be a class that can be created without constructor arguments",
            );
        }

        return $reflection->newInstance();
    }

    /**
     * @param object $state as it was created
     *
     * @return array<string, StateProperty> by name, without computed ones
     *
     * @throws InvalidArgumentException when a property cannot be a key
     */
    public static function of(object $state): array
    {
        $reflection = new ReflectionClass($state);
        $written = DeclaredProperties::written($state, $reflection);
        $properties = [];
        foreach (DeclaredProperties::of($reflection) as $property) {
            $name = $property->getName();
            if ($property->isVirtual()) {
                continue;
            }
            if ($property->isReadOnly()) {
                throw new InvalidArgumentException($state::class . "::\${$name} is readonly, so it cannot be state");
            }
            if ($property->hasHooks()) {
                // They would run again on every load and rollback, with a value that they have already changed.
                throw new InvalidArgumentException(
                    $state::class . "::\${$name} has a hook and a value of its own, so it cannot be state",
                );
            }
            if (!$property->isPromoted() && in_array($name, $written, true)) {
                throw new InvalidArgumentException(
                    $state::class . "::\${$name} gets its default in the constructor; put it on the property",
                );
            }
            $properties[$name] = new StateProperty($state, $property);
        }

        if ($properties === []) {
            throw new InvalidArgumentException($state::class
            . ' has no public property that stores a value, so it cannot hold state');
        }

        return $properties;
    }
}
