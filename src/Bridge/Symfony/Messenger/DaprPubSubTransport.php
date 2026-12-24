<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Messenger;

use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Exceptions\DaprException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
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

    /**
     * @throws InvalidArgumentException when the message has a delay
     * @throws TransportException when the event was not published, or it is not known whether it was
     */
    public function send(Envelope $envelope): Envelope
    {
        if (($envelope->last(DelayStamp::class)?->getDelay() ?? 0) > 0) {
            throw new InvalidArgumentException(
                'Dapr cannot delay an event, so a message with a DelayStamp cannot be sent. Schedule a job of Dapr that sends the message.',
            );
        }
        $encoded = $this->serializer->encode($envelope);

        $headers = $encoded['headers'] ?? [];

        try {
            $this->pubsub->publish(
                pubsubName: $this->pubsubName,
                topicName: $this->topic,
                data: self::isJson($headers) ? self::decode($encoded['body']) : $encoded['body'],
                metadata: self::deliverable($headers),
            );
        } catch (DaprException $failure) {
            throw new TransportException($failure->getMessage(), previous: $failure);
        }

        return $envelope;
    }

    /**
     * The sidecar delivers metadata as HTTP headers, and cannot deliver an event at all if the name of one is not allowed there.
     * Messenger's own serializer names a header after the class of each stamp, with backslashes.
     *
     * @param array<string, string> $headers of the encoded message
     *
     * @return array<string, string>
     */
    private static function deliverable(array $headers): array
    {
        return array_filter(
            $headers,
            static fn(int|string $name): bool => preg_match('/^[\w!#$%&\'*+.^`|~-]+$/D', (string) $name) === 1,
            ARRAY_FILTER_USE_KEY,
        );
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

    public function get(): never
    {
        throw new InvalidArgumentException(
            'You cannot receive messages from a dapr:// transport. Handle the events with a TopicHandler, see docs/pubsub.md.',
        );
    }

    public function ack(Envelope $envelope): void {}

    public function reject(Envelope $envelope): void {}
}
