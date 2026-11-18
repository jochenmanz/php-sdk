<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseInitialAlpha1;
use Dapr\Proto\Runtime\V1\TopicEventRequest;
use Dapr\PubSub\StreamingMessage;
use Dapr\PubSub\StreamingSubscription;
use Dapr\PubSub\TopicEventStream;
use PHPUnit\Framework\TestCase;

final class StreamingSubscriptionTest extends TestCase
{
    public function testOptionsAndRawBytesArePreservedAndExplicitStatusesAreSent(): void
    {
        $stream = $this->stream("\x00\xff");
        $subscription = new StreamingSubscription($stream, 'redis', 'orders', ['rawPayload' => 'true'], 'dead');
        $initial = $stream->writes[0]->getInitialRequest();
        self::assertSame('orders', $initial->getTopic());
        self::assertSame('true', $initial->getMetadata()['rawPayload']);
        self::assertSame('dead', $initial->getDeadLetterTopic());
        self::assertTrue($subscription->processNext(static function (StreamingMessage $message): DeliveryStatus {
            self::assertSame("\x00\xff", $message->data);
            self::assertSame('event-id', $message->id);
            self::assertSame('source', $message->source);
            return DeliveryStatus::DROP;
        }));
        self::assertSame('event-id', $stream->writes[1]->getEventProcessed()->getId());
        self::assertSame(2, $stream->writes[1]->getEventProcessed()->getStatus()->getStatus());
        self::assertFalse($subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS));
        self::assertTrue($stream->finished);
    }

    public function testDecodeAndHandlerFailuresRetryAndPropagate(): void
    {
        foreach ([
            static fn(StreamingMessage $m): mixed => $m->json(),
            static function (): never {
                throw new \RuntimeException('handler failed');
            },
        ] as $handler) {
            $stream = $this->stream('invalid json');
            $subscription = new StreamingSubscription($stream, 'redis', 'orders');
            try {
                $subscription->processNext($handler);
                self::fail('Expected handler failure');
            } catch (\JsonException|\RuntimeException) {
                self::assertSame(1, $stream->writes[1]->getEventProcessed()->getStatus()->getStatus());
                self::assertTrue($stream->cancelled);
            }
        }
    }

    public function testCancellationInsideHandlerAcknowledgesOnlyItsCompletedResult(): void
    {
        $stream = $this->stream('{"ok":true}');
        $subscription = new StreamingSubscription($stream, 'redis', 'orders');
        $subscription->processNext(static function (StreamingMessage $message) use ($subscription): DeliveryStatus {
            self::assertSame(['ok' => true], $message->json());
            $subscription->cancel();
            return DeliveryStatus::SUCCESS;
        });
        self::assertSame(0, $stream->writes[1]->getEventProcessed()->getStatus()->getStatus());
        self::assertTrue($stream->cancelled);
        self::assertFalse($subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS));
    }

    public function testReentrantProcessingIsCallerMisuseAndDoesNotAcknowledgeSuccess(): void
    {
        $stream = $this->stream('data');
        $subscription = new StreamingSubscription($stream, 'redis', 'orders');
        $this->expectException(IllegalStateTransition::class);
        try {
            $subscription->processNext(static fn(): bool => $subscription->processNext(
                static fn(): DeliveryStatus => DeliveryStatus::SUCCESS,
            ));
        } finally {
            self::assertSame(1, $stream->writes[1]->getEventProcessed()->getStatus()->getStatus());
        }
    }

    public function testAcknowledgementFailureDoesNotReplayTheHandler(): void
    {
        $stream = $this->stream('data');
        $subscription = new StreamingSubscription($stream, 'redis', 'orders');
        $stream->failWrites = true;
        $calls = 0;
        try {
            $subscription->processNext(static function () use (&$calls): DeliveryStatus {
                ++$calls;
                return DeliveryStatus::SUCCESS;
            });
            self::fail('Expected write failure');
        } catch (\RuntimeException $error) {
            self::assertSame('write failed', $error->getMessage());
        }
        self::assertSame(1, $calls);
        self::assertTrue($stream->cancelled);
        self::assertFalse($subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS));
    }

    public function testTerminalStatusIsPropagated(): void
    {
        $stream = $this->stream('data');
        $stream->frames = [];
        $stream->terminalError = new GrpcException(14, 'sidecar lost');
        $subscription = new StreamingSubscription($stream, 'redis', 'orders');
        $this->expectException(GrpcException::class);
        $subscription->processNext(static fn(): DeliveryStatus => DeliveryStatus::SUCCESS);
    }

    public function testCancellationWhileReadingDoesNotDispatchOrAcknowledgeBufferedDelivery(): void
    {
        $stream = $this->stream('data');
        $subscription = new StreamingSubscription($stream, 'redis', 'orders');
        $stream->onRead = static function () use ($subscription): void {
            $subscription->cancel();
        };
        self::assertFalse($subscription->processNext(static function (): never {
            self::fail('Cancelled delivery must remain unacknowledged');
        }));
        self::assertCount(1, $stream->writes);
        self::assertTrue($stream->cancelled);
    }

    public function testInitializationFailureCancelsTheAllocatedStream(): void
    {
        $stream = $this->stream('data');
        $this->expectException(\InvalidArgumentException::class);
        try {
            new StreamingSubscription($stream, '', 'orders');
        } finally {
            self::assertTrue($stream->cancelled);
            self::assertSame([], $stream->writes);
        }
    }

    private function stream(string $data): FakeTopicEventStream
    {
        return new FakeTopicEventStream([
            new SubscribeTopicEventsResponseAlpha1([
                'initial_response' => new SubscribeTopicEventsResponseInitialAlpha1(),
            ]),
            new SubscribeTopicEventsResponseAlpha1(['event_message' => new TopicEventRequest([
                'id' => 'event-id',
                'source' => 'source',
                'type' => 'test',
                'spec_version' => '1.0',
                'data' => $data,
                'data_content_type' => 'application/octet-stream',
                'topic' => 'orders',
                'pubsub_name' => 'redis',
            ])]),
        ]);
    }
}

final class FakeTopicEventStream implements TopicEventStream
{
    /** @var list<SubscribeTopicEventsRequestAlpha1> */
    public array $writes = [];
    public bool $cancelled = false;
    public bool $finished = false;
    public bool $failWrites = false;
    public ?\Throwable $terminalError = null;
    public ?\Closure $onRead = null;

    /** @param list<SubscribeTopicEventsResponseAlpha1> $frames */
    public function __construct(
        public array $frames,
    ) {}

    public function write(SubscribeTopicEventsRequestAlpha1 $request): void
    {
        if ($this->failWrites) {
            throw new \RuntimeException('write failed');
        }
        $this->writes[] = $request;
    }

    public function read(): ?SubscribeTopicEventsResponseAlpha1
    {
        if ($this->onRead !== null) {
            ($this->onRead)();
        }
        return array_shift($this->frames);
    }

    public function finish(): void
    {
        $this->finished = true;
        if ($this->terminalError !== null) {
            throw $this->terminalError;
        }
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }
}
