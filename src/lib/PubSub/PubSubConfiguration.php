<?php

declare(strict_types=1);

namespace Dapr\PubSub;

/**
 * Typed configuration for pub/sub defaults and subscriptions.
 */
class PubSubConfiguration
{
    /**
     * @param string $default Default pubsub component name.
     * @param Subscription[] $subscriptions Explicit subscription declarations.
     */
    public function __construct(
        public readonly string $default = 'pubsub',
        public readonly array $subscriptions = [],
    ) {}
}
