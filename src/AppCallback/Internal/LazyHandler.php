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
 * A registered handler. The resolver is asked for a named one each time, because only it knows how long the handler lives.
 *
 * @internal
 */
final class LazyHandler
{
    /** Identifier passed to the resolver; the class name for an instance, or `null` for a closure. */
    public readonly ?string $identifier;

    public function __construct(
        private readonly TopicHandler|InputBindingHandler|JobHandler|InvocationHandler|Closure|string $handler,
    ) {
        $this->identifier = match (true) {
            is_string($handler) => $handler,
            $handler instanceof Closure => null,
            default => $handler::class,
        };
    }

    public function resolve(HandlerResolver $resolver): object
    {
        // @mago-expect analysis:invalid-return-statement — mago does not count a Closure as an object
        return is_string($this->handler) ? $resolver->resolve($this->handler) : $this->handler;
    }
}
