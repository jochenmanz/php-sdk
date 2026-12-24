<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\InvocationHandler;
use Dapr\AppCallback\JobHandler;
use Dapr\AppCallback\TopicHandler;

/**
 * @internal
 */
final class LazyHandler
{
    private ?object $resolved;

    /** Identifier passed to the resolver; the class name for an instance, or `null` for a closure. */
    public readonly ?string $identifier;

    public function __construct(TopicHandler|InputBindingHandler|JobHandler|InvocationHandler|Closure|string $handler)
    {
        // @mago-expect analysis:invalid-property-assignment-value — mago does not count a Closure as an object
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
