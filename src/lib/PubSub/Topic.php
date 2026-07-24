<?php

declare(strict_types=1);


namespace Dapr\PubSub;

use Dapr\Client\DaprClient;
use Dapr\exceptions\DaprException;
use Psr\Log\LoggerInterface;

/**
 * Class Topic
 * @package Dapr\PubSub
 */
class Topic
{
    public function __construct(
        private readonly string $pubsub,
        private readonly string $topic,
        private readonly DaprClient $client,
        private readonly LoggerInterface|null $logger = null,
    ) {}

    /**
     * Publish an event to the topic
     *
     * @param CloudEvent|mixed $event The event to publish
     * @param array|null $metadata Additional metadata to pass to the component
     * @param string $content_type The header to include in the publish request. Ignored when $event is a CloudEvent
     *
     * @return bool Whether the event was successfully dispatched
     */
    public function publish(mixed $event, null|array $metadata = null, string $contentType = 'application/json'): bool
    {
        if ($this->logger !== null) {
            $this->logger->debug('Sending {event} to {topic}', ['event' => $event, 'topic' => $this->topic]);
        } else {
            $this->client->logger->debug('Sending {event} to {topic}', ['event' => $event, 'topic' => $this->topic]);
        }

        if ($event instanceof CloudEvent) {
            $contentType = 'application/cloudevents+json';
            $event = $event->toArray();
        }

        try {
            $this->client->publishEvent($this->pubsub, $this->topic, $event, $metadata ?? [], $contentType);
            return true;
        } catch (DaprException) {
            return false;
        }
    }
}
