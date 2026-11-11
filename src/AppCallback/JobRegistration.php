<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use LogicException;

/**
 * A registered job handler: for one job name, or for every job without its own handler when the name is `null`.
 *
 * @internal
 */
final readonly class JobRegistration
{
    public function __construct(
        public ?string $name,
        public LazyHandler $handler,
    ) {}

    /**
     * Resolves the handler on first use and runs it for one trigger.
     *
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
