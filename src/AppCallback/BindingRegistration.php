<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use LogicException;

/**
 * A registered input binding: the component's name, the route the sidecar calls and the handler.
 *
 * @internal
 */
final readonly class BindingRegistration
{
    public function __construct(
        public string $name,
        public string $route,
        public LazyHandler $handler,
    ) {}

    /**
     * Resolves the handler on first use and runs it for one event.
     *
     * @throws LogicException when the handler is neither an {@see InputBindingHandler} nor a closure
     */
    public function dispatch(HandlerResolver $resolver, BindingEvent $event): mixed
    {
        $handler = $this->handler->resolve($resolver);

        return match (true) {
            $handler instanceof InputBindingHandler => $handler->handle($event),
            $handler instanceof Closure => $handler($event),
            default => throw new LogicException(
                'Binding handler ' . $handler::class . ' must implement ' . InputBindingHandler::class,
            ),
        };
    }
}
