<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use JsonSerializable;

/**
 * Sends the events of a subscription that match a CEL expression to their own path, such as
 * `new RoutingRule('event.type == "order.created"', '/orders/created')`. The sidecar tries the rules in order and
 * delivers the rest to the subscription's route.
 *
 * @see https://docs.dapr.io/developing-applications/building-blocks/pubsub/howto-route-messages/
 */
final readonly class RoutingRule implements JsonSerializable
{
    public function __construct(
        public string $match,
        public string $path,
    ) {}

    /**
     * @return array{match: string, path: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['match' => $this->match, 'path' => $this->path];
    }
}
