<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Exceptions\DaprException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Publishes to one topic, so that the code using it does not repeat the names.
 */
final readonly class Topic
{
    public function __construct(
        private string $pubsubName,
        private string $topic,
        private PubSubHandler $pubSubHandler,
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * @param array<string, string|int|bool> $metadata request metadata, such as `ttlInSeconds`
     * @param string $contentType content type of `$event`; a {@see CloudEvent} is always sent as
     *                            `application/cloudevents+json`
     *
     * @throws DaprException when the sidecar rejects the event or cannot be reached
     */
    public function publish(mixed $event, array $metadata = [], string $contentType = 'application/json'): void
    {
        // Omit the payload from logs to avoid leaking event data.
        $this->logger->debug('Publishing an event to {pubsub}/{topic}', [
            'pubsub' => $this->pubsubName,
            'topic' => $this->topic,
        ]);

        if ($event instanceof CloudEvent) {
            $contentType = 'application/cloudevents+json';
        }

        $this->pubSubHandler->publish($this->pubsubName, $this->topic, $event, $metadata, $contentType);
    }
}
