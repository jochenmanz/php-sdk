<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\PublishedEvent;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class DaprPubSubTransportTest extends TestCase
{
    public function testAMessageNeedsNoHeadersAsWithTheDefaultSerializer(): void
    {
        $sidecar = new FakeSidecar();
        $serializer = new PhpSerializer();
        $message = new Envelope(new \stdClass());

        new DaprPubSubTransport($sidecar->client()->pubsub, $serializer, 'pubsub', 'orders')->send($message);

        self::assertEquals(
            [new PublishedEvent('pubsub', 'orders', $serializer->encode($message)['body'])],
            $sidecar->published(),
        );
    }

    #[TestWith(['application/json'])]
    #[TestWith(['application/vnd.shop+json; charset=utf-8'])]
    public function testAJsonMessageArrivesAsAnObjectInATopicHandler(string $type): void
    {
        $sidecar = new FakeSidecar();
        $json = '{"id":"o-1","labels":{},"lines":[]}';
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('encode')->willReturn(['body' => $json, 'headers' => ['Content-Type' => $type]]);

        new DaprPubSubTransport($sidecar->client()->pubsub, $serializer, 'pubsub', 'orders')->send(new Envelope(new \stdClass()));

        self::assertSame($json, $sidecar->requests[0]->body);
    }

    /** Dapr delivers metadata as HTTP headers, and loses an event with a name that HTTP does not allow. */
    public function testTheStampsOfMessengerDoNotPreventTheDelivery(): void
    {
        $sidecar = new FakeSidecar();
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer
            ->method('encode')
            ->willReturn([
                'body' => '{"id":"o-1"}',
                'headers' => [ // as Messenger's Serializer writes them
                    'type' => 'App\Message\OrderPlaced',
                    'X-Message-Stamp-Symfony\Component\Messenger\Stamp\BusNameStamp' => '[{"busName":"messenger.bus.default"}]',
                    'Content-Type' => 'application/json',
                ],
            ]);

        new DaprPubSubTransport($sidecar->client()->pubsub, $serializer, 'pubsub', 'orders')->send(new Envelope(
            new \stdClass(),
        ));

        self::assertSame(
            ['type' => 'App\Message\OrderPlaced', 'Content-Type' => 'application/json'],
            $sidecar->published('orders')[0]->metadata,
        );
    }

    /** Dapr delivers events to the app itself, so the transport has nothing to receive or to confirm. */
    public function testTheTransportOnlySends(): void
    {
        $sidecar = new FakeSidecar();
        $transport = new DaprPubSubTransport($sidecar->client()->pubsub, $this->createStub(SerializerInterface::class));

        $this->assertSame([], iterator_to_array($transport->get()));
        $transport->ack(new Envelope(new \stdClass()));
        $transport->reject(new Envelope(new \stdClass()));
        $this->assertSame([], $sidecar->requests);
    }
}
