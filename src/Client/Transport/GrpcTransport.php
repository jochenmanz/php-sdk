<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

use Dapr\Client\DaprHttpClient;
use Dapr\Client\SidecarConfig;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Schema;

/**
 * Default {@see RpcTransport}. Opens a connection for each call: these calls are rare, and an idle connection would need
 * upkeep between them.
 */
final readonly class GrpcTransport implements RpcTransport
{
    /**
     * @param ?float $timeout seconds a whole call may take, connecting included (`null` for no limit)
     * @param float $connectTimeout seconds to wait for the connection
     */
    public function __construct(
        private SidecarConfig $config,
        private ?float $timeout = DaprHttpClient::DEFAULT_TIMEOUT,
        private float $connectTimeout = DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
    ) {}

    /**
     * @throws \InvalidArgumentException when the SDK has no message definitions for `$method`
     */
    #[\Override]
    public function call(string $method, array $request): array
    {
        if (!array_key_exists("/{$method}", Schema::RPCS)) {
            throw new \InvalidArgumentException("The SDK does not support the gRPC method {$method}");
        }
        $began = hrtime(true);
        $channel = Channel::open($this->config, min($this->connectTimeout, $this->timeout ?? INF));
        try {
            $left = $this->timeout === null ? null : max(0.0, $this->timeout - ((hrtime(true) - $began) / 1e9));

            return $channel->unary("/{$method}", $request, $left);
        } finally {
            $channel->close();
        }
    }
}
