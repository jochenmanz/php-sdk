<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\Workflow\NotRegisteredException;

/**
 * Turns a registered workflow or activity into something to call: a closure is one already, a class is built.
 *
 * @internal
 */
final class HandlerInstance
{
    private function __construct() {}

    /**
     * @throws NotRegisteredException when the handler is neither callable nor an invokable class
     */
    public static function of(?HandlerResolver $resolver, callable|string $handler): callable
    {
        if (!is_string($handler) || $resolver === null && is_callable($handler)) {
            return $handler;
        }
        $built = $resolver?->resolve($handler) ?? self::create($handler);

        // @mago-expect analysis:impossible-type-comparison,never-return — mago does not see that an object may be invokable
        return is_callable($built)
            ? $built
            : throw new NotRegisteredException($built::class . ' must have an __invoke() method.');
    }

    private static function create(string $class): object
    {
        if (!class_exists($class)) {
            throw new NotRegisteredException("'{$class}' is neither callable nor a class.");
        }

        // @mago-expect analysis:unknown-class-instantiation — verified with class_exists() above
        return new $class();
    }
}
