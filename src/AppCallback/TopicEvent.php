<?php

declare(strict_types=1);

namespace Dapr\AppCallback;

use Dapr\AppCallback\Internal\PayloadType;
use Dapr\Exceptions\Http\MalformedPayload;
use Dapr\PubSub\CloudEvent;

final readonly class TopicEvent
{
    /**
     * @param CloudEvent $event the decoded event; a raw (non-CloudEvent) bulk entry is wrapped in a synthesized one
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

    /**
     * Hydrates the event payload into an instance of `$type`, matching the `$as` parameter of client read methods.
     *
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     *
     * @throws MalformedPayload when the payload does not fit the class
     */
    public function dataAs(string $type): object
    {
        return PayloadType::hydrate($type, $this->event->data ?? null);
    }
}
