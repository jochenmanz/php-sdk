<?php

declare(strict_types=1);

namespace Dapr\Bridge\Psr11\Internal;

use Dapr\AppCallback\Internal\HandlerResolver;
use LogicException;
use Psr\Container\ContainerInterface;

/**
 * {@see HandlerResolver} that takes the identifier as a service ID of any PSR-11 container.
 *
 * Symfony wires it with a service locator, which reaches private services and builds a handler only when the first
 * event for it arrives.
 *
 * @internal
 *
 * @internal
 */
final readonly class Psr11HandlerResolver implements HandlerResolver
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    #[\Override]
    public function resolve(string $id): object
    {
        return self::asObject($this->container->get($id), $id);
    }

    private static function asObject(mixed $handler, string $id): object
    {
        return is_object($handler)
            ? $handler
            : throw new LogicException("Handler service '{$id}' is " . get_debug_type($handler) . ', not an object');
    }
}
