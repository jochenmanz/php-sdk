<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Closure;
use Dapr\PubSub\Subscription;

/**
 * Registry of the callbacks an app handles beyond actors: topics, input bindings and jobs.
 *
 * Registration is plain PHP: interface implementations, closures, or string identifiers that a
 * {@see HandlerResolver} turns into handlers on first dispatch. There is no container, scanning or framework type.
 * The binding and job registrations are added by the work that serves those callbacks.
 *
 * {@see DaprAppHandler} reads the registry once, when it is constructed. Registrations made afterwards do not reach
 * handlers that already exist.
 */
final class AppCallbacks
{
    /** @var list<TopicRegistration> */
    private array $topics = [];

    /**
     * Registers a topic subscription.
     *
     * The handler is a {@see TopicHandler}, a closure with the same shape (`fn(TopicEvent): ?DeliveryStatus`), or an
     * identifier for the {@see HandlerResolver}. `null` only declares the subscription: discovery lists it, but its
     * deliveries are not routed by the handler and go to the fallback.
     */
    public function topic(Subscription $subscription, TopicHandler|Closure|string|null $handler = null): static
    {
        // @mago-expect analysis:possibly-invalid-argument — mago does not count a Closure as an object; LazyHandler takes both
        $lazy = $handler === null ? null : new LazyHandler($handler);
        $this->topics[] = new TopicRegistration($subscription, $lazy);

        return $this;
    }

    /**
     * @return list<TopicRegistration>
     *
     * @internal
     */
    public function topics(): array
    {
        return $this->topics;
    }
}
