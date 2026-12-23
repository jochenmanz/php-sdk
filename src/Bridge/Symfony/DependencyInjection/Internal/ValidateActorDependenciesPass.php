<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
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
        if (!$container->hasDefinition(ActorConfig::class)) {
            return;
        }

        // ActorStateManager has its own factory for states and caches, outside this actor constructor check.
        $services = StaticActorServiceLocator::entries($container);
        if ($services === null) {
            return;
        }

        /** @var array<string, class-string<Actor>> $actors */
        $actors = $container->getDefinition(ActorConfig::class)->getArgument(0);
        $config = new ActorConfig($actors);
        foreach ($actors as $class) {
            $this->validateConstructor(new ReflectionClass($class), $config->getStateTypes($class), $services);
        }
    }

    /**
     * @param array<string, class-string> $states
     * @param array<array-key, mixed> $services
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
                && ($services[$type->getName()] ?? null) !== null
            ) {
                continue;
            }

            throw new ObjectCreationFailed(
                "Cannot create '{$actor->name}': no value or service for parameter \${$name}",
            );
        }
    }
}
