<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\PubSub\Subscription;
use LogicException;

/**
 * A registered subscription and, unless it only declares the subscription, its handler.
 *
 * @internal
 */
final readonly class TopicRegistration
{
    public function __construct(
        public Subscription $subscription,
        public ?LazyHandler $handler,
    ) {}

    /**
     * Resolves the handler on first use and runs it for one event.
     *
     * @throws LogicException when the handler is neither a {@see TopicHandler} nor a closure, or returns another type
     */
    public function dispatch(HandlerResolver $resolver, TopicEvent $event): DeliveryStatus
    {
        $handler = ($this->handler ?? throw new LogicException('Subscription has no handler'))->resolve($resolver);
        // @mago-expect analysis:mixed-assignment — a closure's return type is not enforced; it is checked below
        $result = match (true) {
            $handler instanceof TopicHandler => $handler->handle($event),
            $handler instanceof Closure => $handler($event),
            default => throw new LogicException(
                'Topic handler ' . $handler::class . ' must implement ' . TopicHandler::class,
            ),
        };

        return match (true) {
            $result === null => DeliveryStatus::SUCCESS,
            $result instanceof DeliveryStatus => $result,
            default => throw new LogicException(
                'Topic handler must return a DeliveryStatus or null, got ' . get_debug_type($result),
            ),
        };
    }
}
