<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Dapr\Grpc\GrpcStatus;
use Throwable;

/**
 * The sidecar ended a gRPC call with an error. Only features that have no HTTP API use gRPC, such as the workflow
 * worker.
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
