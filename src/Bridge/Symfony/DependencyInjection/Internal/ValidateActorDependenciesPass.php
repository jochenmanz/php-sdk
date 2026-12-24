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

        $services = StaticActorServiceLocator::entries($container);
        if ($services === null) {
            return;
        }

        /** @var array<string, class-string<Actor>> $actors */
        $actors = $container->getDefinition(ActorConfig::class)->getArgument(0);
        new ActorConfig($actors); // rejects classes that Dapr could not call
        foreach ($actors as $class) {
            $this->validateConstructor(new ReflectionClass($class), $services);
        }
    }

    /**
     * @param array<array-key, mixed> $services
     */
    private function validateConstructor(ReflectionClass $actor, array $services): void
    {
        if (!$actor->isInstantiable()) {
            throw new ObjectCreationFailed("Cannot create '{$actor->name}': class is not instantiable");
        }

        foreach ($actor->getConstructor()?->getParameters() ?? [] as $parameter) {
            $name = $parameter->getName();
            if ($parameter->isOptional() || $name === 'id') {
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
