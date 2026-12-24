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

        $headers = $encoded['headers'] ?? [];

        $this->pubsub->publish(
            pubsubName: $this->pubsubName,
            topicName: $this->topic,
            data: self::isJson($headers) ? self::decode($encoded['body']) : $encoded['body'],
            metadata: $headers,
        );

        return $envelope;
    }

    /**
     * @param array<string, string> $headers of the encoded message
     */
    private static function isJson(array $headers): bool
    {
        $type = array_change_key_case($headers)['content-type'] ?? '';

        return preg_match('#^application/(?:[^;]+\+)?json\s*(?:;|$)#i', $type) === 1;
    }

    /**
     * The client encodes what it publishes, so JSON that is encoded already would arrive as text. Objects stay objects,
     * because an empty one would become a list as an array.
     *
     * @throws \JsonException
     */
    private static function decode(string $json): mixed
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }

    public function get(): iterable
    {
        return [];
    }

    public function ack(Envelope $envelope): void {}

    public function reject(Envelope $envelope): void {}
}
