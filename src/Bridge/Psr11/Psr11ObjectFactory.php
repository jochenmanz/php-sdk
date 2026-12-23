<?php

declare(strict_types=1);

namespace Dapr\Bridge\Psr11;

use Dapr\Actors\Internal\ConstructorCall;
use Dapr\Actors\ObjectFactory;
use Dapr\Exceptions\ObjectCreationFailed;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;

/**
 * {@see ObjectFactory} that fills constructor parameters from any PSR-11 container.
 *
 * PSR-11 cannot pass runtime arguments to a service, so the factory builds the object itself and asks the
 * container only for the typed dependencies. The container must expose each type under its class or interface
 * name, which suits Symfony service locators and any PSR-11 container.
 */
final readonly class Psr11ObjectFactory implements ObjectFactory
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    #[\Override]
    public function make(string $class, array $parameters = []): object
    {
        return new ConstructorCall($this->lookup(...))->make($class, $parameters);
    }

    private function lookup(string $type): ?object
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
