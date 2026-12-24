<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Messenger;

use Dapr\Client\Handlers\PubSubHandler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * @internal
 */
final class DaprPubSubTransport implements TransportInterface
{
    public function __construct(
        private PubSubHandler $pubsub,
        private SerializerInterface $serializer,
        private string $pubsubName = 'pubsub',
        private string $topic = 'messages',
    ) {}

    public function send(Envelope $envelope): Envelope
    {
        $encoded = $this->serializer->encode($envelope);

        $this->pubsub->publish(
            pubsubName: $this->pubsubName,
            topicName: $this->topic,
            data: $encoded['body'],
            metadata: $encoded['headers'] ?? [],
        );

        return $envelope;
    }

    public function get(): iterable
    {
        return [];
    }

    public function ack(Envelope $envelope): void {}

    public function reject(Envelope $envelope): void {}
}
