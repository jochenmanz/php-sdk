<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Client\Handlers\PubSubHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class DaprPubSubTransportTest extends TestCase
{
    private PubSubHandler $pubsub;
    private SerializerInterface $serializer;

    protected function setUp(): void
    {
        $this->pubsub = $this->createMock(PubSubHandler::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
    }

    public function testSendPublishesViaDapr(): void
    {
        $this->serializer->expects($this->once())
            ->method('encode')
            ->willReturn(['body' => ['msg' => 'hello'], 'headers' => ['type' => 'order']]);

        $this->pubsub->expects($this->once())
            ->method('publish')
            ->with('pubsub', 'orders', ['msg' => 'hello'], ['type' => 'order']);

        $transport = new DaprPubSubTransport($this->pubsub, $this->serializer, 'pubsub', 'orders');
        $transport->send(new Envelope(new \stdClass()));
    }

    public function testSendUsesDefaults(): void
    {
        $this->serializer->method('encode')->willReturn(['body' => []]);

        $this->pubsub->expects($this->once())
            ->method('publish')
            ->with('pubsub', 'messages', [], []);

        $transport = new DaprPubSubTransport($this->pubsub, $this->serializer);
        $transport->send(new Envelope(new \stdClass()));
    }

    public function testGetReturnsEmpty(): void
    {
        $transport = new DaprPubSubTransport($this->pubsub, $this->serializer);
        $this->assertSame([], iterator_to_array($transport->get()));
    }

    public function testAckIsNoop(): void
    {
        $this->pubsub->expects($this->never())->method('publish');
        $transport = new DaprPubSubTransport($this->pubsub, $this->serializer);
        $transport->ack(new Envelope(new \stdClass()));
    }

    public function testRejectIsNoop(): void
    {
        $this->pubsub->expects($this->never())->method('publish');
        $transport = new DaprPubSubTransport($this->pubsub, $this->serializer);
        $transport->reject(new Envelope(new \stdClass()));
    }
}
