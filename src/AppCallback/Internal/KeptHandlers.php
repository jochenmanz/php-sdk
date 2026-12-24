<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

/**
 * Creates each handler once, for an app without a container that decides how long its services live.
 *
 * @internal
 */
final class KeptHandlers implements HandlerResolver
{
    /** @var array<string, object> */
    private array $handlers = [];

    public function __construct(
        private readonly HandlerResolver $resolver,
    ) {}

    #[\Override]
    public function resolve(string $id): object
    {
        return $this->handlers[$id] ??= $this->resolver->resolve($id);
    }
}
