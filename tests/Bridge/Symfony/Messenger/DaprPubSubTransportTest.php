<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\PublishedEvent;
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
