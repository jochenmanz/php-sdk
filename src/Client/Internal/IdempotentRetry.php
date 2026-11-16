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
    /** HTTP methods that are safe to repeat: retries never resend a call that may already have changed something. */
    private const array IDEMPOTENT = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    /**
     * Retries a call that is safe to repeat when no response arrived or the sidecar answered `503`. Service invocation
     * is never retried: the SDK cannot know whether the invoked method is safe to repeat.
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
                // Another app's method may have acted before failing; only the caller knows whether it can repeat
                && !str_starts_with($request->getUri()->getPath(), '/v1.0/invoke/')
                && ($failure instanceof ConnectException || $response?->getStatusCode() === 503)
            ),
            static fn(int $attempt): int => min(100 * (2 ** ($attempt - 1)), 2000),
        );
    }
}
