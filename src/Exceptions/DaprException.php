<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * A call to the Dapr sidecar failed.
 *
 * When the sidecar answered with an error status, {@see getStatusCode()} is that status (also the exception code) and
 * {@see getDaprErrorCode()} is the `errorCode` from its JSON error body, such as `ERR_STATE_STORE_NOT_FOUND`. The
 * message is the sidecar's own `message`, or the raw body when the body is not a Dapr error. A call that never got a
 * response throws the subclass {@see SidecarUnavailable}.
 */
class DaprException extends RuntimeException implements DaprThrowable
{
    // @mago-expect lint:excessive-parameter-list — preserves RuntimeException's arguments plus sidecar error context
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?string $daprErrorCode = null,
        private readonly ?int $statusCode = null,
        private readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Builds the exception for an error response, reading Dapr's `{"errorCode": ..., "message": ...}` body.
     */
    public static function fromResponse(ResponseInterface $response, ?Throwable $previous = null): self
    {
        $body = (string) $response->getBody();
        $status = $response->getStatusCode();
        try {
            /** @var mixed $error */
            $error = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $error = null;
        }

        if (is_array($error) && is_string($error['errorCode'] ?? null)) {
            $message = is_string($error['message'] ?? null) ? $error['message'] : $error['errorCode'];

            return new self(
                "{$error['errorCode']}: {$message}",
                $status,
                $previous,
                $error['errorCode'],
                $status,
                $body,
            );
        }

        return new self(
            $body !== '' ? $body : "Dapr sidecar answered HTTP {$status}",
            $status,
            $previous,
            null,
            $status,
            $body,
        );
    }

    /**
     * The `errorCode` the sidecar sent, such as `ERR_STATE_STORE_NOT_FOUND`; null when it sent none.
     */
    public function getDaprErrorCode(): ?string
    {
        return $this->daprErrorCode;
    }

    /**
     * The HTTP status the sidecar answered with; null when there was no response.
     */
    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    /** The sidecar's raw error body, including building-block details; null when there was no response. */
    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }
}
