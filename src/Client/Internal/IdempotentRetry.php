<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The opt-in retry policy of the default HTTP client.
 *
 * @internal
 */
final class IdempotentRetry
{
    /** Eligible HTTP methods; calls into application code are excluded separately. */
    private const array IDEMPOTENT = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    /**
     * Retries a call that is safe to repeat when no response arrived or the sidecar answered `503`. Service invocation,
     * actor calls and output bindings are never retried: their HTTP method does not describe their side effects.
     */
    public static function middleware(int $retries): callable
    {
        return Middleware::retry(
            static fn(
                int $attempt,
                RequestInterface $request,
                ?ResponseInterface $response = null,
                ?\Throwable $failure = null,
            ): bool => (
                $attempt < $retries
                && in_array(strtoupper($request->getMethod()), self::IDEMPOTENT, true)
                // Application code may have acted before failing; only the caller knows whether it can repeat
                && !str_starts_with($request->getUri()->getPath(), '/v1.0/invoke/')
                && !str_starts_with($request->getUri()->getPath(), '/v1.0/actors/')
                && !str_starts_with($request->getUri()->getPath(), '/v1.0/bindings/')
                && ($failure instanceof ConnectException || $response?->getStatusCode() === 503)
            ),
            static fn(int $attempt): int => min(100 * (2 ** ($attempt - 1)), 2000),
        );
    }
}
