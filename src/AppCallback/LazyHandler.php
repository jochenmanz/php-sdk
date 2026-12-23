<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;

/**
 * @internal
 */
final class LazyHandler
{
    private ?object $resolved;

    /** What the resolver builds the handler from; the class of a ready-made one, `null` for a closure. */
    public readonly ?string $identifier;

    public function __construct(object|string $handler)
    {
        $this->resolved = is_string($handler) ? null : $handler;
        $this->identifier = match (true) {
            is_string($handler) => $handler,
            $handler instanceof Closure => null,
            default => $handler::class,
        };
    }

    public function resolve(HandlerResolver $resolver): object
    {
        return $this->resolved ??= $resolver->resolve((string) $this->identifier);
    }
}
