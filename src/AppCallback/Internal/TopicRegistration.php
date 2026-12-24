<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use Closure;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\PubSub\Subscription;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;

/**
 * @internal
 */
final readonly class TopicRegistration
{
    public function __construct(
        public Subscription $subscription,
        public ?LazyHandler $handler,
        public bool $declared = false,
    ) {}

    /**
     * Returns the subscriptions that a handler class declares with `#[Subscription]` attributes.
     *
     * @return non-empty-list<Subscription>
     *
     * @throws InvalidArgumentException when the class does not implement `TopicHandler` or declares no subscriptions
     */
    public static function declaredBy(string $class): array
    {
        if (!is_subclass_of($class, TopicHandler::class)) {
            throw new InvalidArgumentException("{$class} must be a class that implements " . TopicHandler::class);
        }
        $subscriptions = [];
        foreach (new ReflectionClass($class)->getAttributes(Subscription::class) as $attribute) {
            $subscriptions[] = $attribute->newInstance();
        }

        return $subscriptions !== []
            ? $subscriptions
            : throw new InvalidArgumentException(
                "{$class} does not declare a topic: add #[Subscription('pubsub', 'topic')]",
            );
    }

    /**
     * @return non-empty-list<string> the delivery path of the subscription and those of its routing rules
     */
    public function paths(): array
    {
        $paths = [$this->subscription->route];
        foreach ($this->subscription->rules as $rule) {
            $paths[] = $rule->path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * Returns whether this attribute-declared subscription is overridden by an explicit registration in `$other` for
     * the same handler and topic.
     */
    public function isReplacedBy(self $other): bool
    {
        return (
            $this->declared
            && !$other->declared
            && $other->handler?->identifier === $this->handler?->identifier
            && $other->subscription->pubsubName === $this->subscription->pubsubName
            && $other->subscription->topic === $this->subscription->topic
        );
    }

    /**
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
            $result === null => DeliveryStatus::Success,
            $result instanceof DeliveryStatus => $result,
            default => throw new LogicException(
                'Topic handler must return a DeliveryStatus or null, got ' . get_debug_type($result),
            ),
        };
    }
}
