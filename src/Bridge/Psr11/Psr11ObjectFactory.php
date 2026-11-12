<?php

declare(strict_types=1);

namespace Dapr\Bridge\Psr11;

use Dapr\Actors\ConstructorObjectFactory;
use Dapr\exceptions\ObjectCreationFailed;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * {@see \Dapr\Actors\ObjectFactory} that fills constructor parameters from any PSR-11 container.
 *
 * PSR-11 cannot pass runtime arguments to a service, so the factory builds the object itself and asks the
 * container only for the typed dependencies. The container must expose each type under its class or interface
 * name, which suits Symfony service locators and any PSR-11 container.
 */
final class Psr11ObjectFactory extends ConstructorObjectFactory
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function lookup(string $type): ?object
    {
        try {
            return $this->container->has($type) ? self::asObject($this->container->get($type), $type) : null;
        } catch (ContainerExceptionInterface $e) {
            throw new ObjectCreationFailed("Cannot resolve service '{$type}' from the container", previous: $e);
        }
    }

    private static function asObject(mixed $service, string $type): object
    {
        return is_object($service)
            ? $service
            : throw new ObjectCreationFailed(
                "Service '{$type}' from the container is " . get_debug_type($service) . ', not an object',
            );
    }
}
