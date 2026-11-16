<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Exceptions\DaprException;
use Psr\Log\LoggerInterface;

/**
 * One topic of one pub/sub component, to publish to repeatedly. Equivalent to
 * `$client->pubsub->publish($pubsub, $topic, ...)`.
 */
class Topic
{
    public function __construct(
        private readonly string $pubsub,
        private readonly string $topic,
        private readonly PubSubHandler $pubSubHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Publish an event to the topic
     *
     * @param CloudEvent|mixed $event The event to publish
     * @param array|null $metadata Additional metadata to pass to the component
     * @param string $contentType The header to include in the publish request. Ignored when $event is a CloudEvent
     *
     * @throws DaprException when the sidecar rejects the event or cannot be reached
     */
    public function publish(mixed $event, ?array $metadata = null, string $contentType = 'application/json'): void
    {
        $this->logger->debug('Sending {event} to {topic}', ['event' => $event, 'topic' => $this->topic]);

        if ($event instanceof CloudEvent) {
            $contentType = 'application/cloudevents+json';

            // CloudEvent implements JsonSerializable — PubSubHandler will encode it
        }

        $this->pubSubHandler->publish($this->pubsub, $this->topic, $event, $metadata ?? [], $contentType);
    }
}
