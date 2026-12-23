<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Symfony;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;

final class SymfonyRecordingTopicHandler implements TopicHandler
{
    /** @var list<TopicEvent> */
    public array $received = [];

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->received[] = $event;

        return DeliveryStatus::Success;
    }
}
