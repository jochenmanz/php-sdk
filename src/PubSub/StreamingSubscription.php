<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\AppCallback\DeliveryStatus;
use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestInitialAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestProcessedAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseAlpha1;
use Dapr\Proto\Runtime\V1\TopicEventResponse;

/**
 * Dapr 1.19 alpha subscription worker. The protocol supports individual deliveries, metadata and dead letters;
 * bulk delivery and subscription routing rules are not present in this RPC.
 * No automatic reconnect or replay is performed. Handlers must tolerate broker redelivery.
 */
// @mago-expect lint:cyclomatic-complexity — the stream lifecycle keeps reads, acknowledgements and cleanup together.
final class StreamingSubscription
{
    private SubscriptionPhase $phase = SubscriptionPhase::Open;

    /** @param array<string, string> $metadata */
    public function __construct(
        private readonly TopicEventStream $stream,
        string $pubsubName,
        string $topic,
        array $metadata = [],
        ?string $deadLetterTopic = null,
    ) {
        try {
            if ($pubsubName === '' || $topic === '') {
                throw new \InvalidArgumentException('The pubsub name and topic must be nonempty.');
            }
            $initial = new SubscribeTopicEventsRequestInitialAlpha1([
                'pubsub_name' => $pubsubName,
                'topic' => $topic,
                'metadata' => $metadata,
            ]);
            if ($deadLetterTopic !== null) {
                $initial->setDeadLetterTopic($deadLetterTopic);
            }
            $stream->write(new SubscribeTopicEventsRequestAlpha1(['initial_request' => $initial]));
        } catch (\Throwable $error) {
            $this->cancel();
            throw $error;
        }
    }

    /**
     * @param array<string, string> $metadata Subscription component options, e.g. rawPayload.
     * @param array<string, list<string>> $rpcMetadata Additional gRPC metadata; connection supplies authentication.
     * @param ?float $timeout Optional overall stream deadline in seconds; null keeps the stream unbounded.
     */
    // @mago-expect lint:excessive-parameter-list — component options and RPC metadata have distinct wire contracts.
    public static function connect(
        GrpcConnection $connection,
        string $pubsubName,
        string $topic,
        array $metadata = [],
        ?string $deadLetterTopic = null,
        array $rpcMetadata = [],
        ?float $timeout = null,
    ): self {
        return new self(
            new GrpcTopicEventStream($connection->bidiStream(
                '/dapr.proto.runtime.v1.Dapr/SubscribeTopicEventsAlpha1',
                SubscribeTopicEventsResponseAlpha1::class,
                $rpcMetadata,
                $timeout,
            )),
            $pubsubName,
            $topic,
            $metadata,
            $deadLetterTopic,
        );
    }

    /**
     * Blocks for one delivery. False means the stream ended or was cancelled. Handler/decode exceptions send RETRY
     * and propagate to the caller. An acknowledgement write failure propagates without replaying the handler.
     * @param callable(StreamingMessage): DeliveryStatus $handler
     */
    public function processNext(callable $handler): bool
    {
        if ($this->phase === SubscriptionPhase::Closed) {
            return false;
        }
        if ($this->phase !== SubscriptionPhase::Open) {
            throw IllegalStateTransition::of($this, $this->phase, 'process another delivery');
        }
        try {
            do {
                $frame = $this->stream->read();
                if ($this->cancelled()) {
                    return false;
                }
                if ($frame === null) {
                    $this->stream->finish();
                    $this->phase = SubscriptionPhase::Closed;
                    return false;
                }
                $event = $frame->getEventMessage();
            } while ($event === null);

            $this->phase = SubscriptionPhase::Processing;
            $failure = null;
            try {
                $extensions = $event->getExtensions();
                // @mago-expect analysis:mixed-assignment — decoded protobuf Struct is checked as an array below.
                $raw = $extensions === null
                    ? []
                    : json_decode($extensions->serializeToJsonString(), true, flags: JSON_THROW_ON_ERROR);
                $status = $this->invoke(
                    $handler,
                    new StreamingMessage(
                        $event->getId(),
                        $event->getSource(),
                        $event->getType(),
                        $event->getSpecVersion(),
                        $event->getDataContentType(),
                        $event->getData(),
                        $event->getTopic(),
                        $event->getPubsubName(),
                        $event->getPath(),
                        is_array($raw) ? $raw : [],
                    ),
                );
            } catch (\Throwable $error) {
                $status = DeliveryStatus::RETRY;
                $failure = $error;
            }
            $this->stream->write(new SubscribeTopicEventsRequestAlpha1([
                'event_processed' => new SubscribeTopicEventsRequestProcessedAlpha1([
                    'id' => $event->getId(),
                    'status' => new TopicEventResponse(['status' => match ($status) {
                        DeliveryStatus::SUCCESS => 0,
                        DeliveryStatus::RETRY => 1,
                        DeliveryStatus::DROP => 2,
                    }]),
                ]),
            ]));
            $stopRequested = $this->stopRequested();
            $this->phase = SubscriptionPhase::Open;
            if ($stopRequested) {
                $this->cancel();
            }
            if ($failure !== null) {
                throw $failure;
            }
            return true;
        } catch (\Throwable $error) {
            $this->phase = SubscriptionPhase::Open;
            $this->cancel();
            throw $error;
        }
    }

    /** @param callable(StreamingMessage): DeliveryStatus $handler */
    private function invoke(callable $handler, StreamingMessage $message): DeliveryStatus
    {
        return $handler($message);
    }

    private function stopRequested(): bool
    {
        return $this->phase === SubscriptionPhase::StopRequested;
    }

    private function cancelled(): bool
    {
        return $this->phase === SubscriptionPhase::Closed;
    }

    /** Cancellation during a handler waits for its explicit result before closing the stream. */
    public function cancel(): void
    {
        if ($this->phase === SubscriptionPhase::Closed) {
            return;
        }
        if ($this->phase === SubscriptionPhase::Processing || $this->phase === SubscriptionPhase::StopRequested) {
            $this->phase = SubscriptionPhase::StopRequested;
            return;
        }
        $this->phase = SubscriptionPhase::Closed;
        $this->stream->cancel();
    }

    public function __destruct()
    {
        $this->cancel();
    }
}
