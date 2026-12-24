<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Testing\FakeSidecar;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

class DaprPubSubTransportTest extends TestCase
{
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
