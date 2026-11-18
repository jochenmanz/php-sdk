<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/** A gRPC status, kept separate from HTTP status codes. */
final class GrpcException extends DaprException
{
    /** @param array<string, list<string>> $metadata */
    public function __construct(
        public readonly int $grpcStatus,
        public readonly string $details,
        public readonly array $metadata = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct("gRPC {$grpcStatus}: {$details}", $grpcStatus, $previous);
    }
}
