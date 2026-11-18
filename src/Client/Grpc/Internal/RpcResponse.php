<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc\Internal;

use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Google\Protobuf\Internal\Message;
use Grpc\UnaryCall;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;

/** @internal Owns native response completion and terminal status interpretation for unary and streaming calls. */
final class RpcResponse
{
    /**
     * @template T of Message
     * @param UnaryCall<T> $call
     * @param class-string<T> $responseType
     * @return PromiseInterface<T>
     */
    public static function promise(UnaryCall $call, string $responseType): PromiseInterface
    {
        /** @var Promise<T> $promise */
        $promise = new Promise(
            static function () use (&$promise, $call, $responseType): void {
                /** @var Promise<T> $promise */
                try {
                    [$response, $status] = $call->wait();
                    self::assertStatus($status);
                    if (!$response instanceof $responseType) {
                        throw new DaprException('The gRPC sidecar returned no response message.');
                    }
                    $promise->resolve($response);
                } catch (\Throwable $error) {
                    $promise->reject(
                        $error instanceof DaprException
                            ? $error
                            : new DaprException('gRPC call failed: ' . $error->getMessage(), previous: $error),
                    );
                }
            },
            static function () use (&$promise, $call): void {
                $call->cancel();
                $promise->reject(new GrpcException(1, 'The gRPC call was cancelled.'));
            },
        );

        return $promise;
    }

    public static function assertStatus(\stdClass $status): void
    {
        $code = is_int($status->code ?? null) ? $status->code : 2;
        if ($code !== 0) {
            $details = is_string($status->details ?? null) ? $status->details : 'Unknown gRPC failure';
            $metadata = [];
            if (is_array($status->metadata ?? null)) {
                // @mago-expect analysis:mixed-assignment — native grpc trailers are untyped and narrowed below
                foreach ($status->metadata as $key => $values) {
                    if (!is_string($key) || !is_array($values)) {
                        continue;
                    }
                    $metadata[$key] = array_values(array_filter($values, is_string(...)));
                }
            }
            throw new GrpcException($code, $details, $metadata);
        }
    }
}
