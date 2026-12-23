<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Laravel;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;

final class RecordingTopicHandler implements TopicHandler
{
    public static int $instances = 0;

    /** @var list<TopicEvent> */
    public array $received = [];

    public function __construct()
    {
        ++self::$instances;
    }

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->received[] = $event;

        return DeliveryStatus::Success;
    }
}
