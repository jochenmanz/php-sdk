<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Messenger;

use Dapr\Client\Handlers\PubSubHandler;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

class DaprPubSubTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private PubSubHandler $pubsub,
    ) {}

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $parsed = parse_url($dsn);

        $pubsubName = $options['pubsub_name']
            ?? ($parsed['host'] ?? 'pubsub');
        $topic = $options['topic']
            ?? (trim($parsed['path'] ?? '', '/') ?: 'messages');

        return new DaprPubSubTransport(
            pubsub: $this->pubsub,
            serializer: $serializer,
            pubsubName: $pubsubName,
            topic: $topic,
        );
    }

    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, 'dapr://');
    }
}
