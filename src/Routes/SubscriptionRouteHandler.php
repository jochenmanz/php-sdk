<?php

declare(strict_types=1);

namespace Dapr\Routes;

use Dapr\PubSub\Subscriptions;

class SubscriptionRouteHandler
{
    public function __construct(
        private Subscriptions $subscriptions,
    ) {}

    public function __invoke(): Subscriptions
    {
        return $this->subscriptions;
    }
}
