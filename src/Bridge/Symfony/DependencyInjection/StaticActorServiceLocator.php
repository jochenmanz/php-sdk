<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\Actors\ActorRuntime;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ServiceLocator;

/** @internal */
final class StaticActorServiceLocator
{
    /** @return array<array-key, mixed>|null */
    public static function entries(ContainerBuilder $container): ?array
    {
        $runtime = self::exactDefinition($container, new Reference(ActorRuntime::class), ActorRuntime::class);
        $factory = self::exactDefinition(
            $container,
            self::argument($runtime, '$factory', 2),
            Psr11ObjectFactory::class,
        );
        $locator = self::exactDefinition(
            $container,
            self::argument($factory, '$container', 0),
            ServiceLocator::class,
        );

        return self::arrayEntries(self::argument($locator, '$factories', 0));
    }

    private static function exactDefinition(ContainerBuilder $container, mixed $service, string $class): ?Definition
    {
        if ($service instanceof Reference) {
            $id = (string) $service;
            $service = $container->has($id) ? $container->findDefinition($id) : null;
        }

        if (
            $service instanceof Definition
            && $service->getClass() === $class
            && $service->getFactory() === null
            && !$service->isSynthetic()
        ) {
            return $service;
        }

        return null;
    }

    private static function argument(?Definition $definition, string $name, int $position): mixed
    {
        $arguments = $definition?->getArguments() ?? [];

        return $arguments[$name] ?? $arguments[$position] ?? null;
    }

    /** @return array<array-key, mixed>|null */
    private static function arrayEntries(mixed $argument): ?array
    {
        return is_array($argument) ? $argument : null;
    }
}
