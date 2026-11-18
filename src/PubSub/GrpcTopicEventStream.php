<?php

declare(strict_types=1);

namespace Dapr\PubSub;

use Dapr\Client\Grpc\GrpcConnection;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsRequestAlpha1;
use Dapr\Proto\Runtime\V1\SubscribeTopicEventsResponseAlpha1;
use Grpc\BidiStreamingCall;

final class GrpcTopicEventStream implements TopicEventStream
{
    /** @param BidiStreamingCall<SubscribeTopicEventsResponseAlpha1> $call */
    public function __construct(
        private readonly BidiStreamingCall $call,
    ) {}

    #[\Override]
    public function write(SubscribeTopicEventsRequestAlpha1 $request): void
    {
        // @mago-expect analysis:possibly-invalid-argument — grpc/grpc declares ByteBuffer, but serializes protobuf Message instances.
        $this->call->write($request);
    }

    #[\Override]
    public function read(): ?SubscribeTopicEventsResponseAlpha1
    {
        // @mago-expect analysis:mixed-assignment — grpc/grpc returns the decoder's protobuf instance without a typed generic.
        $response = $this->call->read();
        if ($response === null || $response instanceof SubscribeTopicEventsResponseAlpha1) {
            return $response;
        }
        throw new \UnexpectedValueException('Unexpected pubsub stream response type.');
    }

    #[\Override]
    public function finish(): void
    {
        GrpcConnection::assertStatus($this->call->getStatus());
    }

    #[\Override]
    public function cancel(): void
    {
        $this->call->cancel();
    }
}
