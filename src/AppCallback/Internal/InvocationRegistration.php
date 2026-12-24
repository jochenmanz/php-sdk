<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\InvocationHandler;
use LogicException;

/**
 * @internal
 */
final readonly class InvocationRegistration
{
    /** @var non-empty-list<string> uppercase HTTP method names */
    public array $httpMethods;

    /**
     * @param non-empty-list<string> $httpMethods case-insensitive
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
