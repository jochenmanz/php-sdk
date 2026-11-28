<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use ReflectionClass;
use ReflectionNamedType;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** @internal */
final class ValidateActorDependenciesPass implements CompilerPassInterface
{
    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasDefinition(ActorConfig::class)
            || !$container->hasDefinition(Psr11ObjectFactory::class)
            || !$container->has(ObjectFactory::class)
            || $container->findDefinition(ObjectFactory::class) !== $container->getDefinition(Psr11ObjectFactory::class)
        ) {
            return;
        }

        /** @var Reference $locator configured by DaprExtension and retained through optimization */
        $locator = $container->getDefinition(Psr11ObjectFactory::class)->getArgument(0);
        /** @var array<string, mixed> $services resolved locator entries by constructor type */
        $services = $container->findDefinition((string) $locator)->getArgument(0);
        /** @var array<array-key, class-string> $actors configured by DaprExtension */
        $actors = $container->getDefinition(ActorConfig::class)->getArgument(0);
        $config = new ActorConfig($actors);
        foreach ($actors as $class) {
            $this->validateConstructor(new ReflectionClass($class), $config->getStateTypes($class), $services);
        }
    }

    /**
     * @param array<string, class-string> $states
     * @param array<string, mixed> $services
     */
    private function validateConstructor(ReflectionClass $actor, array $states, array $services): void
    {
        if (!$actor->isInstantiable()) {
            throw new ObjectCreationFailed("Cannot create '{$actor->name}': class is not instantiable");
        }

        foreach ($actor->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            if ($parameter->isOptional() || $name === 'id' || array_key_exists($name, $states)) {
                continue;
            }

            $type = $parameter->getType();
            if (
                $type instanceof ReflectionNamedType
                && !$type->isBuiltin()
                && array_key_exists($type->getName(), $services)
            ) {
                continue;
            }

            throw new ObjectCreationFailed(
                "Cannot create '{$actor->name}': no value or service for parameter \${$name}",
            );
        }
    }
}
