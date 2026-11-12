<?php

declare(strict_types=1);

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransportFactory;
use Dapr\Client\Handlers\PubSubHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class DaprPubSubTransportFactoryTest extends TestCase
{
    public function testSupportsDaprDsn(): void
    {
        $factory = new DaprPubSubTransportFactory($this->createMock(PubSubHandler::class));

        $this->assertTrue($factory->supports('dapr://default', []));
        $this->assertFalse($factory->supports('amqp://localhost', []));
        $this->assertFalse($factory->supports('redis://localhost', []));
    }

    public function testCreateTransportFromDsn(): void
    {
        $factory = new DaprPubSubTransportFactory($this->createMock(PubSubHandler::class));
        $serializer = $this->createMock(SerializerInterface::class);

        $transport = $factory->createTransport('dapr://pubsub/orders', [], $serializer);

        $this->assertInstanceOf(DaprPubSubTransport::class, $transport);
    }

    public function testCreateTransportExtractsTopicFromPath(): void
    {
        $factory = new DaprPubSubTransportFactory($this->createMock(PubSubHandler::class));
        $serializer = $this->createMock(SerializerInterface::class);

        $transport = $factory->createTransport('dapr://my-pubsub/my-topic', [], $serializer);
        $ref = new \ReflectionClass($transport);

        $this->assertSame('my-pubsub', $ref->getProperty('pubsubName')->getValue($transport));
        $this->assertSame('my-topic', $ref->getProperty('topic')->getValue($transport));
    }

    public function testCreateTransportWithOptionsOverridesDsn(): void
    {
        $factory = new DaprPubSubTransportFactory($this->createMock(PubSubHandler::class));
        $serializer = $this->createMock(SerializerInterface::class);

        $options = ['pubsub_name' => 'custom-pubsub', 'topic' => 'custom-topic'];
        $transport = $factory->createTransport('dapr://ignored', $options, $serializer);
        $ref = new \ReflectionClass($transport);

        $this->assertSame('custom-pubsub', $ref->getProperty('pubsubName')->getValue($transport));
        $this->assertSame('custom-topic', $ref->getProperty('topic')->getValue($transport));
    }

    public function testNullOptionsFallBackToTheDsn(): void
    {
        $factory = new DaprPubSubTransportFactory($this->createStub(PubSubHandler::class));

        $transport = $factory->createTransport(
            'dapr://my-pubsub/my-topic',
            ['pubsub_name' => null, 'topic' => null],
            $this->createStub(SerializerInterface::class),
        );
        $ref = new \ReflectionClass($transport);

        $this->assertSame('my-pubsub', $ref->getProperty('pubsubName')->getValue($transport));
        $this->assertSame('my-topic', $ref->getProperty('topic')->getValue($transport));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function nonStringOptions(): iterable
    {
        yield 'pubsub_name' => [['pubsub_name' => 5], 'The pubsub_name option must be a string.'];
        yield 'topic' => [['topic' => ['orders']], 'The topic option must be a string.'];
        yield 'pubsub_name is reported before topic' => [
            ['pubsub_name' => false, 'topic' => 1],
            'The pubsub_name option must be a string.',
        ];
    }

    /** @param array<string, mixed> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonStringOptions')]
    public function testNonStringOptionIsRejected(array $options, string $message): void
    {
        $factory = new DaprPubSubTransportFactory($this->createStub(PubSubHandler::class));

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage($message);
        $factory->createTransport('dapr://pubsub/orders', $options, $this->createStub(SerializerInterface::class));
    }
}
