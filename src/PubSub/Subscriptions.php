<?php

declare(strict_types=1);

namespace Dapr\PubSub;

class Subscriptions implements \JsonSerializable
{
    /**
     * @param Subscription[] $subscriptions
     */
    public function __construct(
        public array $subscriptions = [],
    ) {}

    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->subscriptions;
    }
}
