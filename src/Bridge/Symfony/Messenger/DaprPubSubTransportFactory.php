<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Messenger;

use Dapr\Client\Handlers\PubSubHandler;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * @implements TransportFactoryInterface<DaprPubSubTransport>
 *
 * @internal
 */
final class DaprPubSubTransportFactory implements TransportFactoryInterface
{
    public function __construct(
        private PubSubHandler $pubsub,
    ) {}

    /**
     * @param array<array-key, mixed> $options
     */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): TransportInterface
    {
        $parsed = parse_url($dsn) ?: [];
        /** @var array{host?: string, path?: string} $parsed parse_url returns string values for these components. */

        $configuredPubsubName = self::stringOption($options, 'pubsub_name');
        $configuredTopic = self::stringOption($options, 'topic');
        $pubsubName = $configuredPubsubName ?? $parsed['host'] ?? 'pubsub';
        $topic = $configuredTopic ?? (trim($parsed['path'] ?? '', '/') ?: 'messages');

        return new DaprPubSubTransport(
            pubsub: $this->pubsub,
            serializer: $serializer,
            pubsubName: $pubsubName,
            topic: $topic,
        );
    }

    /**
     * @param array<array-key, mixed> $options
     */
    private static function stringOption(array $options, string $name): ?string
    {
        return match (true) {
            ($options[$name] ?? null) === null => null,
            is_string($options[$name]) => $options[$name],
            default => throw new \TypeError("The {$name} option must be a string."),
        };
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, 'dapr://');
    }
}
