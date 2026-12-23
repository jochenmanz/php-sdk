<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Exceptions\DaprException;
use Psr\Log\LoggerInterface;

class Topic
{
    public function __construct(
        private readonly string $pubsub,
        private readonly string $topic,
        private readonly PubSubHandler $pubSubHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param string $contentType The header to include in the publish request. Ignored when $event is a CloudEvent
     *
     * @throws DaprException when the sidecar rejects the event or cannot be reached
     */
    public function publish(mixed $event, ?array $metadata = null, string $contentType = 'application/json'): void
    {
        // Never the event itself: payloads stay out of the logs, as they do for every other call
        $this->logger->debug('Publishing an event to {pubsub}/{topic}', [
            'pubsub' => $this->pubsub,
            'topic' => $this->topic,
        ]);

        if ($event instanceof CloudEvent) {
            $contentType = 'application/cloudevents+json';
        }

        $this->pubSubHandler->publish($this->pubsub, $this->topic, $event, $metadata ?? [], $contentType);
    }
}
