<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\InputBindingHandler;
use Dapr\AppCallback\Internal\HandlerResolver;
use LogicException;

/**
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
