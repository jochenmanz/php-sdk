<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

/**
 * Handles the events of one topic subscription. A bulk delivery calls it once per entry.
 *
 * A `Closure` with the same parameter and return shape is accepted wherever a handler is registered.
 */
interface TopicHandler
{
    /**
     * @return DeliveryStatus|null `null` counts as {@see DeliveryStatus::SUCCESS}. Throwing makes the sidecar
     *                             redeliver the event: the callback answers 500 (a bulk entry answers `RETRY`).
     */
    public function handle(TopicEvent $event): ?DeliveryStatus;
}
