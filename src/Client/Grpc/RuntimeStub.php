<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc;

use Google\Protobuf\Internal\Message;
use Grpc\BaseStub;
use Grpc\BidiStreamingCall;
use Grpc\ServerStreamingCall;
use Grpc\UnaryCall;

/** @internal Wire adapter; callers use GrpcConnection. */
final class RuntimeStub extends BaseStub
{
    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @param array{timeout?: int} $options
     * @return UnaryCall<T>
     */
    public function unary(
        string $method,
        Message $request,
        string $responseType,
        array $metadata,
        array $options,
    ): UnaryCall {
        // gRPC consumes this pair as a class name, not a PHP callable; its annotation loses the response generic.
        // @mago-expect analysis:less-specific-nested-argument-type,invalid-return-statement
        return $this->_simpleRequest($method, $request, [$responseType, 'decode'], $metadata, $options);
    }

    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @param array{timeout?: int} $options
     * @return ServerStreamingCall<T>
     */
    public function serverStream(
        string $method,
        Message $request,
        string $responseType,
        array $metadata,
        array $options,
    ): ServerStreamingCall {
        // @mago-expect analysis:less-specific-nested-argument-type — grpc's decoder pair is not invoked as a callable
        return $this->_serverStreamRequest($method, $request, [$responseType, 'decode'], $metadata, $options);
    }

    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @param array{timeout?: int} $options
     * @return BidiStreamingCall<T>
     */
    public function bidiStream(string $method, string $responseType, array $metadata, array $options): BidiStreamingCall
    {
        // @mago-expect analysis:less-specific-nested-argument-type — grpc's decoder pair is not invoked as a callable
        return $this->_bidiRequest($method, [$responseType, 'decode'], $metadata, $options);
    }
}
