<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * A call to the Dapr sidecar failed.
 *
 * When the sidecar returned an error response, {@see getStatusCode()} holds the HTTP status (also the exception code)
 * and {@see getDaprErrorCode()} holds the JSON `errorCode` (such as `ERR_STATE_STORE_NOT_FOUND`). The message is the
 * sidecar's `message`, or the raw body for non-Dapr error payloads. Calls that receive no response throw
 * {@see SidecarUnavailable}.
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

    public function getDaprErrorCode(): ?string
    {
        return $this->daprErrorCode;
    }

    public function getStatusCode(): ?int
    {
        return $this->statusCode;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    /**
     * Shows the cause as text only: Guzzle's exceptions hold the request, and with it the API token.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $cause = $this->getPrevious();

        return [
            'message' => $this->getMessage(),
            'code' => $this->getCode(),
            'file' => $this->getFile(),
            'line' => $this->getLine(),
            'daprErrorCode' => $this->daprErrorCode,
            'statusCode' => $this->statusCode,
            'responseBody' => $this->responseBody,
            'trace' => $this->getTraceAsString(),
            'previous' => $cause === null ? null : $cause::class . ": {$cause->getMessage()}",
        ];
    }
}
