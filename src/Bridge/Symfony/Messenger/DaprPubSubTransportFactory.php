<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Messenger;

use Dapr\Client\Handlers\PubSubHandler;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * @implements TransportFactoryInterface<DaprPubSubTransport>
 */
class DaprPubSubTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private PubSubHandler $pubsub,
    ) {}

    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $parsed = parse_url($dsn) ?: [];
        /** @var array{host?: string, path?: string} $parsed parse_url returns string values for these components. */

        if (($options['pubsub_name'] ?? null) !== null && !is_string($options['pubsub_name'])) {
            throw new \TypeError('The pubsub_name option must be a string.');
        }

        if (($options['topic'] ?? null) !== null && !is_string($options['topic'])) {
            throw new \TypeError('The topic option must be a string.');
        }

        /** @var string|null $configuredPubsubName Explicit option validated above. */
        $configuredPubsubName = $options['pubsub_name'] ?? null;
        /** @var string|null $configuredTopic Explicit option validated above. */
        $configuredTopic = $options['topic'] ?? null;
        $pubsubName = $configuredPubsubName ?? $parsed['host'] ?? 'pubsub';
        $topic = $configuredTopic ?? (trim($parsed['path'] ?? '', '/') ?: 'messages');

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
