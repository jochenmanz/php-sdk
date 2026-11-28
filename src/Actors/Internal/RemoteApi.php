<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorTrait;
use Dapr\Actors\Attributes\ActorInterface;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;

/**
 * Builds an actor class's remote API: the methods of the #[ActorInterface] interfaces it
 * implements (including methods those interfaces inherit), minus static, magic and Actor
 * methods. Built once per registered class when ActorConfig boots.
 *
 * @internal
 */
final class RemoteApi
{
    /**
     * @param class-string $class
     * @return array<string, string> lower-cased method name => declared name
     *
     * @throws InvalidArgumentException when a marked interface declares an SDK method name
     */
    public static function forClass(string $class): array
    {
        $api = [];
        foreach (new ReflectionClass($class)->getInterfaces() as $interface) {
            if ($interface->getAttributes(ActorInterface::class) === []) {
                continue;
            }
            foreach ($interface->getMethods() as $method) {
                if (self::isExcluded($method)) {
                    continue;
                }
                self::assertNotSdkMethod($interface, $method);
                $api[strtolower($method->getName())] = $method->getName();
            }
        }

        return $api;
    }

    private static function isExcluded(ReflectionMethod $method): bool
    {
        return (
            $method->isStatic()
            || str_starts_with($method->getName(), '__')
            || $method->getDeclaringClass()->getName() === Actor::class
        );
    }

    private static function assertNotSdkMethod(ReflectionClass $interface, ReflectionMethod $method): void
    {
        if (
            new ReflectionClass(Actor::class)->hasMethod($method->getName())
            || new ReflectionClass(ActorTrait::class)->hasMethod($method->getName())
        ) {
            throw new InvalidArgumentException(
                "{$interface->getName()}::{$method->getName()}() reuses an SDK actor method name and cannot be remote API",
            );
        }
    }
}
