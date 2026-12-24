<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransportFactory;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\PublishedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Envelope;

class DaprPubSubTransportFactoryTest extends TestCase
{
    public function testSupportsDaprDsn(): void
    {
        $factory = new DaprPubSubTransportFactory(new FakeSidecar()->client()->pubsub);

        $this->assertTrue($factory->supports('dapr://default', []));
        $this->assertFalse($factory->supports('amqp://localhost', []));
        $this->assertFalse($factory->supports('redis://localhost', []));
    }

    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function destinations(): iterable
    {
        yield 'dsn' => ['dapr://my-pubsub/my-topic', [], 'my-pubsub', 'my-topic'];
        yield 'overrides' => ['dapr://ignored', ['pubsub_name' => 'custom-pubsub', 'topic' => 'custom-topic'], 'custom-pubsub', 'custom-topic'];
        yield 'null options' => ['dapr://my-pubsub/my-topic', ['pubsub_name' => null, 'topic' => null], 'my-pubsub', 'my-topic'];
        yield 'default topic' => ['dapr://my-pubsub', [], 'my-pubsub', 'messages'];
    }

    /** @param array<string, mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('destinations')]
    public function testCreatedTransportPublishesToDestination(string $dsn, array $options, string $pubsubName, string $topic): void
    {
        $sidecar = new FakeSidecar();
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => 'payload', 'headers' => ['kind' => 'test']]);
        $envelope = new Envelope(new \stdClass());
        $transport = new DaprPubSubTransportFactory($sidecar->client()->pubsub)
            ->createTransport($dsn, $options, $serializer);
        self::assertSame($envelope, $transport->send($envelope));
        self::assertEquals(
            [new PublishedEvent($pubsubName, $topic, 'payload', metadata: ['kind' => 'test'])],
            $sidecar->published(),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function nonStringOptions(): iterable
    {
        yield 'pubsub_name' => [['pubsub_name' => 5], 'The pubsub_name option must be a string.'];
        yield 'topic' => [['topic' => ['orders']], 'The topic option must be a string.'];
        yield 'pubsub_name validated before topic' => [
            ['pubsub_name' => false, 'topic' => 1],
            'The pubsub_name option must be a string.',
        ];
    }

    /** @param array<string, mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonStringOptions')]
    public function testNonStringOptionIsRejected(array $options, string $message): void
    {
        $factory = new DaprPubSubTransportFactory(new FakeSidecar()->client()->pubsub);

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage($message);
        $factory->createTransport('dapr://pubsub/orders', $options, $this->createStub(SerializerInterface::class));
    }
}
