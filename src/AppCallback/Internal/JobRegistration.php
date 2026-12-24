<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use LogicException;

/**
 * @internal
 */
final readonly class JobRegistration
{
    public function __construct(
        public ?string $name,
        public LazyHandler $handler,
    ) {}

    /**
     * @throws LogicException when the handler is neither a {@see JobHandler} nor a closure
     */
    public function dispatch(HandlerResolver $resolver, JobEvent $event): void
    {
        $handler = $this->handler->resolve($resolver);

        match (true) {
            $handler instanceof JobHandler => $handler->handle($event),
            $handler instanceof Closure => $handler($event),
            default => throw new LogicException(
                'Job handler ' . $handler::class . ' must implement ' . JobHandler::class,
            ),
        };
    }
}
