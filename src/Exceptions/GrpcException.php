<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Dapr\Grpc\GrpcStatus;
use Throwable;

/**
 * The sidecar terminated a gRPC call with an error status. Used only by features without an HTTP API, such as the
 * workflow worker and `jobs->list()`.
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
