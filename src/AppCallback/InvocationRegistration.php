<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use LogicException;

/**
 * @internal
 */
final readonly class InvocationRegistration
{
    /** @var non-empty-list<string> upper case, as a request carries them */
    public array $httpMethods;

    /**
     * @param non-empty-list<string> $httpMethods in any case
     */
    public function __construct(
        public string $method,
        array $httpMethods,
        public LazyHandler $handler,
    ) {
        $this->httpMethods = array_map(strtoupper(...), $httpMethods);
    }

    public function route(): string
    {
        return '/' . ltrim($this->method, '/');
    }

    /**
     * @throws LogicException when the handler is neither an {@see InvocationHandler} nor a closure
     */
    public function dispatch(HandlerResolver $resolver, InvocationEvent $event): mixed
    {
        $handler = $this->handler->resolve($resolver);

        return match (true) {
            $handler instanceof InvocationHandler => $handler->handle($event),
            $handler instanceof Closure => $handler($event),
            default => throw new LogicException(
                'Invocation handler ' . $handler::class . ' must implement ' . InvocationHandler::class,
            ),
        };
    }
}
