<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\AppCallback;

use Closure;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;

final class RecordingTopicHandler implements TopicHandler
{
    /** @var list<TopicEvent> */
    public array $events = [];

    /**
     * @param (Closure(TopicEvent): ?DeliveryStatus)|null $behaviour
     */
    public function __construct(
        private readonly ?Closure $behaviour = null,
    ) {}

    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $this->events[] = $event;

        return $this->behaviour === null ? null : ($this->behaviour)($event);
    }
}
