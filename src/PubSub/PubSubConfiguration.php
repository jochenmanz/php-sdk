<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use InvalidArgumentException;

/**
 * Typed configuration for pub/sub defaults and subscriptions.
 */
class PubSubConfiguration
{
    /**
     * @param string $default Default pubsub component name.
     * @param array<array-key, mixed> $subscriptions Explicit subscription declarations.
     *
     * @throws InvalidArgumentException If validation fails
     */
    public function __construct(
        public readonly string $default = 'pubsub',
        public readonly array $subscriptions = [],
    ) {
        $this->validate();
    }

    private function validate(): void
    {
        if ($this->default === '') {
            throw new InvalidArgumentException('Default pubsub name cannot be empty');
        }

        // @mago-expect analysis:mixed-assignment — subscription values are untrusted until the instance check below.
        foreach ($this->subscriptions as $index => $subscription) {
            if (!$subscription instanceof Subscription) {
                throw new InvalidArgumentException(
                    "Subscription at index {$index} must be an instance of " . Subscription::class . ', got '
                        . get_debug_type($subscription),
                );
            }
        }
    }
}
