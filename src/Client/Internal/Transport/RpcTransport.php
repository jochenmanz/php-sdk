<?php

declare(strict_types=1);

namespace Dapr\Client\Internal\Transport;

use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;

/**
 * Calls the sidecar over gRPC. The client handlers use it only for operations without an HTTP API; everything else goes
 * through {@see SidecarTransport}.
 *
 * @internal
 */
interface RpcTransport
{
    /**
     * Executes a unary call. Inside `Concurrent::all()` it suspends the calling task.
     *
     * @param string $method service and method (e.g., `TaskHubSidecarService/ListInstanceIDs`)
     * @param array<string, mixed> $request fields keyed by their protobuf name
     *
     * @return array<string, mixed> the response in the same form
     *
     * @throws GrpcException when the sidecar rejects the call
     * @throws SidecarUnavailable when no response arrived
     */
    public function call(string $method, array $request): array;
}
