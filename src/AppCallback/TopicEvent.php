<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\PubSub\CloudEvent;

/**
 * One event delivered to a topic handler.
 */
final readonly class TopicEvent
{
    /**
     * @param string $pubsubName the pub/sub component the subscription belongs to
     * @param string $topic the subscribed topic
     * @param CloudEvent $event the decoded event; a raw (non-CloudEvent) bulk entry is wrapped in a synthesised one
     * @param array<string, string> $metadata the request headers (multiple values joined with `, `, never the
     *                                        sidecar's API token), overridden by the entry's own metadata for a bulk entry
     * @param string|null $entryId the bulk entry ID; `null` for a single delivery
     */
    public function __construct(
        public string $pubsubName,
        public string $topic,
        public CloudEvent $event,
        public array $metadata = [],
        public ?string $entryId = null,
    ) {}
}
