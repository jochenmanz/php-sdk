<?php

declare(strict_types=1);

namespace Dapr\Client\Grpc;

use Dapr\Client\SidecarConfig;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Google\Protobuf\Internal\Message;
use Grpc\BidiStreamingCall;
use Grpc\ChannelCredentials;
use Grpc\ServerStreamingCall;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\RejectedPromise;

/** One authenticated connection, finite deadlines, and no automatic retries. */
// @mago-expect lint:cyclomatic-complexity — connection validation and status/auth boundaries are kept together
final class GrpcConnection implements RpcInvoker
{
    private readonly RuntimeStub $stub;
    private readonly SidecarConfig $config;
    private readonly int $timeoutMicros;

    public function __construct(?SidecarConfig $config = null, float $timeout = 60.0)
    {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > (PHP_INT_MAX / 1_000_000)) {
            throw new \InvalidArgumentException('The gRPC timeout must be a positive finite number of seconds.');
        }
        if (!extension_loaded('grpc') || !class_exists(ChannelCredentials::class) || !class_exists(Message::class)) {
            throw new DaprException(
                'gRPC requires ext-grpc, grpc/grpc and google/protobuf. HTTP clients do not require them.',
            );
        }
        $this->config = $config ?? SidecarConfig::fromEnvironment();
        $this->timeoutMicros = max(1, (int) ($timeout * 1_000_000));
        $host = $this->config->grpcHost;
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $this->stub = new RuntimeStub($host . ':' . $this->config->grpcPort, [
            'credentials' => $this->config->grpcTls
                ? ChannelCredentials::createSsl()
                : ChannelCredentials::createInsecure(),
            'grpc.enable_retries' => 0,
        ]);
    }

    public static function fromEnvironment(float $timeout = 60.0): self
    {
        return new self(SidecarConfig::fromEnvironment(), $timeout);
    }

    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @return PromiseInterface<T>
     */
    #[\Override]
    public function unary(
        string $method,
        Message $request,
        string $responseType,
        array $metadata = [],
    ): PromiseInterface {
        try {
            $call = $this->stub->unary($method, $request, $responseType, $this->metadata($metadata), $this->options());
        } catch (\Throwable $error) {
            /** @var RejectedPromise<T, DaprException> $rejected */
            // @mago-expect lint:inline-variable-return — the local records the rejected promise's fulfillment generic
            $rejected = new RejectedPromise(
                new DaprException('gRPC call could not start: ' . $error->getMessage(), previous: $error),
            );
            return $rejected;
        }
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

    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @return ServerStreamingCall<T>
     */
    public function serverStream(
        string $method,
        Message $request,
        string $responseType,
        array $metadata = [],
        ?float $timeout = null,
    ): ServerStreamingCall {
        return $this->stub->serverStream(
            $method,
            $request,
            $responseType,
            $this->metadata($metadata),
            self::streamOptions($timeout),
        );
    }

    /**
     * @template T of Message
     * @param class-string<T> $responseType
     * @param array<string, list<string>> $metadata
     * @return BidiStreamingCall<T>
     */
    public function bidiStream(
        string $method,
        string $responseType,
        array $metadata = [],
        ?float $timeout = null,
    ): BidiStreamingCall {
        return $this->stub->bidiStream(
            $method,
            $responseType,
            $this->metadata($metadata),
            self::streamOptions($timeout),
        );
    }

    /** Stream consumers must check the terminal status after reading the stream. */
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

    /**
     * @param array<string, list<string>> $metadata
     * @return array<string, list<string>>
     */
    private function metadata(array $metadata): array
    {
        $metadata = array_change_key_case($metadata, CASE_LOWER);
        if ($this->config->apiToken !== null) {
            $metadata['dapr-api-token'] = [$this->config->apiToken];
        }

        return $metadata;
    }

    /** @return array{timeout: int} */
    private function options(): array
    {
        return ['timeout' => $this->timeoutMicros];
    }

    /**
     * Streams are intentionally unbounded when timeout is null; callers own cancellation and reconnection.
     * @return array{timeout?: int}
     */
    private static function streamOptions(?float $timeout): array
    {
        if ($timeout === null) {
            return [];
        }
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > (PHP_INT_MAX / 1_000_000)) {
            throw new \InvalidArgumentException(
                'The stream timeout must be null or a positive finite number of seconds.',
            );
        }

        return ['timeout' => max(1, (int) ($timeout * 1_000_000))];
    }
}
