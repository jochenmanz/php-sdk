<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\HandlerResolver;

/**
 * @internal
 */
final class LazyHandler
{
    private ?object $resolved;

    /** Identifier passed to the resolver; the class name for an instance, or `null` for a closure. */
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
