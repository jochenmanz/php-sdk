<?php

declare(strict_types=1);

namespace Dapr\Tests\Bridge\Symfony\Messenger;

use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransport;
use Dapr\Exceptions\DaprException;
use Dapr\Testing\FakeSidecar;
use Dapr\Testing\PublishedEvent;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Stamp\DelayStamp;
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

    public function testADelayedMessageIsRefusedInsteadOfSentAtOnce(): void
    {
        $sidecar = new FakeSidecar();
        $transport = new DaprPubSubTransport($sidecar->client()->pubsub, new PhpSerializer());

        try {
            $transport->send(new Envelope(new \stdClass(), [new DelayStamp(3_600_000)]));
            self::fail('The message must be refused');
        } catch (ExceptionInterface $refused) {
            self::assertStringContainsString('cannot delay', $refused->getMessage());
        }
        self::assertSame([], $sidecar->published());

        $transport->send(new Envelope(new \stdClass(), [new DelayStamp(0)])); // as Messenger sends to a failure transport
        self::assertCount(1, $sidecar->published());
    }

    public function testAMessageThatWasNotPublishedIsAFailureOfMessenger(): void
    {
        $sidecar = new FakeSidecar();
        $sidecar->respond('POST', '/v1.0/publish/pubsub/messages', new Response(500, [], 'no broker'));
        $transport = new DaprPubSubTransport($sidecar->client()->pubsub, new PhpSerializer());

        try {
            $transport->send(new Envelope(new \stdClass()));
            self::fail('The caller must learn of it');
        } catch (TransportException $failure) {
            self::assertInstanceOf(DaprException::class, $failure->getPrevious());
        }
    }

    /** `messenger:consume` would otherwise wait for ever. */
    public function testReceivingFromTheTransportFails(): void
    {
        $transport = new DaprPubSubTransport(new FakeSidecar()->client()->pubsub, new PhpSerializer());

        $this->expectException(ExceptionInterface::class);
        $this->expectExceptionMessage('TopicHandler');
        $transport->get();
    }
}
