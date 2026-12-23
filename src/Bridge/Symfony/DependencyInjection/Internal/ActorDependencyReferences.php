<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Dapr\Actors\ActorState;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Finds the services that the classes built by the actor runtime type-hint in their constructors.
 *
 * The runtime builds actors, state objects and caches itself, so Symfony never autowires them. Their service
 * dependencies are exposed through a locator instead.
 *
 * @internal
 */
final class ActorDependencyReferences
{
    /**
     * @param list<mixed> $classes actor, state or cache classes built by the actor runtime, from untyped config
     *
     * @return array<string, Reference> optional references by the class or interface they satisfy
     */
    public static function forClasses(array $classes): array
    {
        $types = [];
        foreach (array_filter($classes, is_string(...)) as $class) {
            foreach (self::constructorTypes($class) as $type) {
                // A state is built by the runtime too, so its own dependencies are the ones to expose.
                $types[] = is_subclass_of($type, ActorState::class) ? self::constructorTypes($type) : [$type];
            }
        }

        $references = [];
        foreach (array_merge(...$types) as $type) {
            $references[$type] = new Reference($type, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        }

        return $references;
    }

    /**
     * @return string[] class and interface names type-hinted by the constructor
     */
    private static function constructorTypes(string $class): array
    {
        if (!class_exists($class)) {
            return [];
        }

        $types = [];
        foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $types[] = $type->getName();
            }
        }

        return $types;
    }
}
