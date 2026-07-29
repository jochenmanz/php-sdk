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
}
