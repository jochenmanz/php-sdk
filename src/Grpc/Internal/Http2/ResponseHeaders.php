<?php

declare(strict_types=1);

namespace Dapr\Grpc\Internal\Http2;

use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\GrpcStatus;

/**
 * The decoded headers or trailers of a response.
 *
 * @internal
 */
final readonly class ResponseHeaders
{
    /**
     * @param array<string, string> $fields
     */
    public function __construct(
        private array $fields,
    ) {}

    /**
     * Returns whether an intermediary answered with something other than gRPC. Interim 1xx headers do not count.
     */
    public function areForeign(): bool
    {
        $http = $this->fields[':status'] ?? '';

        return match (true) {
            $http === '', str_starts_with($http, '1') => false,
            $http === '200' => !str_starts_with(
                $this->fields['content-type'] ?? 'application/grpc',
                'application/grpc',
            ),
            default => true,
        };
    }

    /**
     * Returns the failure these final headers report, or `null` for `GrpcStatus::OK`.
     */
    public function failure(): ?GrpcException
    {
        $code = $this->fields['grpc-status'] ?? null;
        if ($code === null) {
            $http = $this->fields[':status'] ?? 'unknown';

            return new GrpcException(self::statusOf($http), "Non-gRPC response (HTTP status {$http})");
        }
        $status = preg_match('/^[0-9]+$/D', $code) === 1 ? GrpcStatus::tryFrom((int) $code) : null;

        return $status === GrpcStatus::OK
            ? null
            : new GrpcException($status ?? GrpcStatus::UNKNOWN, rawurldecode($this->fields['grpc-message'] ?? ''));
    }

    /**
     * Maps HTTP statuses from intermediaries to gRPC status codes per the gRPC-over-HTTP2 spec.
     */
    private static function statusOf(string $http): GrpcStatus
    {
        return match ($http) {
            '400' => GrpcStatus::INTERNAL,
            '401' => GrpcStatus::UNAUTHENTICATED,
            '403' => GrpcStatus::PERMISSION_DENIED,
            '404' => GrpcStatus::UNIMPLEMENTED,
            '429', '502', '503', '504' => GrpcStatus::UNAVAILABLE,
            default => GrpcStatus::UNKNOWN,
        };
    }
}
