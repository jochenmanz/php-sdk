<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

use Dapr\Client\SidecarConfig;
use Dapr\Grpc\Internal\Channel;

/**
 * Default {@see RpcTransport}. Opens a connection for each call: these calls are rare, and an idle connection would need
 * upkeep between them.
 */
final readonly class GrpcTransport implements RpcTransport
{
    /**
     * @param ?float $timeout seconds to wait for the response (`null` for no limit)
     */
    public function __construct(
        private SidecarConfig $config,
        private ?float $timeout = 60.0,
    ) {}

    #[\Override]
    public function call(string $method, array $request): array
    {
        $channel = Channel::open($this->config);
        try {
            return $channel->unary("/{$method}", $request, $this->timeout);
        } finally {
            $channel->close();
        }
    }
}
