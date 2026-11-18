<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc;

use Google\Protobuf\Internal\Message;
use GuzzleHttp\Promise\PromiseInterface;

/** Injectable boundary shared by runtime and TaskHub clients. */
interface RpcInvoker
{
    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @return PromiseInterface<T>
     */
    public function unary(
        string $method,
        Message $request,
        string $responseType,
        array $metadata = [],
    ): PromiseInterface;
}
