<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseAlpha1;

/** Injectable transport boundary; applications normally use StreamingSubscription::connect(). */
interface TopicEventStream
{
    public function write(SubscribeTopicEventsRequestAlpha1 $request): void;

    public function read(): ?SubscribeTopicEventsResponseAlpha1;

    public function finish(): void;

    public function cancel(): void;
}
