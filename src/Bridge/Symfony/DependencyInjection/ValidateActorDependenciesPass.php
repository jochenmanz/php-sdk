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

        /** @var array<array-key, class-string> $actors configured by DaprExtension */
        $actors = $container->getDefinition(ActorConfig::class)->getArgument('$actors');
        $config = new ActorConfig($actors);
        foreach ($actors as $class) {
            $this->validateConstructor($container, new ReflectionClass($class), $config->getStateTypes($class));
        }
    }

    /** @param array<string, class-string> $states */
    private function validateConstructor(ContainerBuilder $container, ReflectionClass $actor, array $states): void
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
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && $container->has($type->getName())) {
                continue;
            }

            throw new ObjectCreationFailed(
                "Cannot create '{$actor->name}': no value or service for parameter \${$name}",
            );
        }
    }
}
