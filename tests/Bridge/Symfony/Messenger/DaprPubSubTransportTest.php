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
    public function testSendPublishesViaDapr(): void
    {
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects($this->once())
            ->method('encode')
            ->willReturn(['body' => ['msg' => 'hello'], 'headers' => ['type' => 'order']]);

        $pubsub = $this->createMock(PubSubHandler::class);
        $pubsub->expects($this->once())
            ->method('publish')
            ->with('pubsub', 'orders', ['msg' => 'hello'], ['type' => 'order']);

        $transport = new DaprPubSubTransport($pubsub, $serializer, 'pubsub', 'orders');
        $transport->send(new Envelope(new \stdClass()));
    }

    public function testSendUsesDefaults(): void
    {
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => []]);

        $pubsub = $this->createMock(PubSubHandler::class);
        $pubsub->expects($this->once())
            ->method('publish')
            ->with('pubsub', 'messages', [], []);

        $transport = new DaprPubSubTransport($pubsub, $serializer);
        $transport->send(new Envelope(new \stdClass()));
    }

    /** Dapr delivers events to the app itself, so the transport has nothing to receive or to confirm. */
    public function testTheTransportOnlySends(): void
    {
        $pubsub = $this->createMock(PubSubHandler::class);
        $pubsub->expects($this->never())->method('publish');
        $transport = new DaprPubSubTransport($pubsub, $this->createStub(SerializerInterface::class));

        $this->assertSame([], iterator_to_array($transport->get()));
        $transport->ack(new Envelope(new \stdClass()));
        $transport->reject(new Envelope(new \stdClass()));
    }
}
