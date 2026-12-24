<?php

declare(strict_types=1);

namespace Dapr\Client\Internal\Transport;

use Dapr\Client\SidecarConfig;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Schema;
use Dapr\Tracing\Internal\CurrentTrace;
use Dapr\Tracing\Internal\RecordedSpan;

/**
 * Default {@see RpcTransport}. Opens a connection for each call: these calls are rare, and an idle connection would need
 * upkeep between them.
 *
 * @internal
 */
final readonly class GrpcTransport implements RpcTransport
{
    /** What cURL uses when the connect timeout is 0. */
    private const float LONGEST_CONNECT = 300.0;

    private ?float $timeout;

    private float $connectTimeout;

    /**
     * @param ?float $timeout seconds a whole call may take, connecting included (`null` or `0` for no limit)
     * @param float $connectTimeout seconds to wait for the connection (`0` for 300, as over HTTP)
     */
    public function __construct(
        private SidecarConfig $config,
        ?float $timeout = CurlTransport::DEFAULT_TIMEOUT,
        float $connectTimeout = CurlTransport::DEFAULT_CONNECT_TIMEOUT,
    ) {
        $this->timeout = $timeout === 0.0 ? null : $timeout;
        $this->connectTimeout = $connectTimeout === 0.0 ? self::LONGEST_CONNECT : $connectTimeout;
    }

    /**
     * @throws \InvalidArgumentException when the SDK has no message definitions for `$method`
     */
    #[\Override]
    public function call(string $method, array $request): array
    {
        if (!array_key_exists("/{$method}", Schema::RPCS)) {
            throw new \InvalidArgumentException("The SDK does not support the gRPC method {$method}");
        }
        $trace = CurrentTrace::headers();
        $span = RecordedSpan::ofCall($trace, static fn(): array => [$method ?: 'gRPC', ['rpc.system' => 'grpc']]);
        try {
            return $this->callWithin($method, $request, $span?->headers() ?? $trace);
        } catch (\Throwable $failure) {
            $span?->fail($failure);
            throw $failure;
        } finally {
            $span?->end();
        }
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function callWithin(string $method, array $request, array $headers): array
    {
        $began = hrtime(true);
        $channel = Channel::open($this->config, min($this->connectTimeout, $this->timeout ?? INF), $headers);
        try {
            $left = $this->timeout === null ? null : max(0.0, $this->timeout - ((hrtime(true) - $began) / 1e9));

            return $channel->unary("/{$method}", $request, $left);
        } finally {
            $channel->close();
        }
    }
}
