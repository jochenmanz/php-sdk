<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Internal;

use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\GrpcStatus;
use Throwable;

/**
 * The sidecar terminated a gRPC call with an error status. Used only by features without an HTTP API, such as the
 * workflow worker and `jobs->list()`. Applications see a {@see DaprException} with the name of the status as its error code.
 *
 * @internal
 */
final class GrpcException extends DaprException
{
    public function __construct(
        public readonly GrpcStatus $status,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct("{$status->name}: {$message}", $status->value, $previous, $status->name);
    }
}
