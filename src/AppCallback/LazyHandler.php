<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * A registered handler: a ready object or closure, or an identifier that is resolved once, on first use.
 *
 * @internal
 */
final class LazyHandler
{
    private ?object $resolved;

    private readonly ?string $identifier;

    public function __construct(object|string $handler)
    {
        $this->resolved = is_string($handler) ? null : $handler;
        $this->identifier = is_string($handler) ? $handler : null;
    }

    public function resolve(HandlerResolver $resolver): object
    {
        return $this->resolved ??= $resolver->resolve((string) $this->identifier);
    }
}
