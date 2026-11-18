<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Client\Grpc\Internal\RpcResponse;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Proto\Runtime\V1\GetStateResponse;
use Grpc\UnaryCall;
use PHPUnit\Framework\TestCase;

final class RpcResponseTest extends TestCase
{
    public function testCompletionIsLazyAndPreservesTheResponse(): void
    {
        $response = new GetStateResponse(['data' => "\x00\xff", 'etag' => 'revision-2']);
        $call = $this->createMock(UnaryCall::class);
        $call->expects(self::once())->method('wait')->willReturn([$response, (object) ['code' => 0]]);
        $call->expects(self::never())->method('cancel');

        $promise = RpcResponse::promise($call, GetStateResponse::class);
        self::assertSame('pending', $promise->getState());
        self::assertSame($response, $promise->wait());
        self::assertSame($response, $promise->wait());
    }

    public function testFailureStatusWinsOverAbsentResponseAndPreservesBinaryTrailers(): void
    {
        $call = $this->createStub(UnaryCall::class);
        $call->method('wait')->willReturn([null, (object) [
            'code' => 16,
            'details' => 'invalid dapr-api-token',
            'metadata' => ['grpc-status-details-bin' => ["\x00\xff"]],
        ]]);

        try {
            RpcResponse::promise($call, GetStateResponse::class)->wait();
            self::fail('The failed status must reject the promise.');
        } catch (GrpcException $error) {
            self::assertSame(16, $error->grpcStatus);
            self::assertSame('invalid dapr-api-token', $error->details);
            self::assertSame(["\x00\xff"], $error->metadata['grpc-status-details-bin']);
        }
    }

    public function testSuccessfulStatusStillRequiresAResponse(): void
    {
        $call = $this->createStub(UnaryCall::class);
        $call->method('wait')->willReturn([null, (object) ['code' => 0]]);

        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('returned no response message');
        RpcResponse::promise($call, GetStateResponse::class)->wait();
    }

    public function testNativeWaitFailureIsAnSdkExceptionWithItsCause(): void
    {
        $cause = new \RuntimeException('native read failed');
        $call = $this->createStub(UnaryCall::class);
        $call->method('wait')->willThrowException($cause);

        try {
            RpcResponse::promise($call, GetStateResponse::class)->wait();
            self::fail('The native failure must reject the promise.');
        } catch (DaprException $error) {
            self::assertSame($cause, $error->getPrevious());
            self::assertSame('gRPC call failed: native read failed', $error->getMessage());
        }
    }

    public function testSdkFailureIsPreserved(): void
    {
        $cause = new GrpcException(14, 'unavailable');
        $call = $this->createStub(UnaryCall::class);
        $call->method('wait')->willThrowException($cause);

        try {
            RpcResponse::promise($call, GetStateResponse::class)->wait();
            self::fail('The SDK failure must reject the promise.');
        } catch (DaprException $error) {
            self::assertSame($cause, $error);
        }
    }

    public function testCancellationCancelsNativeCallOnceWithoutWaiting(): void
    {
        $call = $this->createMock(UnaryCall::class);
        $call->expects(self::once())->method('cancel');
        $call->expects(self::never())->method('wait');
        $promise = RpcResponse::promise($call, GetStateResponse::class);
        $promise->cancel();
        $promise->cancel();

        try {
            $promise->wait();
            self::fail('The cancelled call must reject the promise.');
        } catch (GrpcException $error) {
            self::assertSame(1, $error->grpcStatus);
        }
    }
}
