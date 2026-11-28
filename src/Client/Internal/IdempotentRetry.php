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
     * Configuration registration and unsubscribe. Store names and IDs arrive percent-encoded, so an encoded slash stays
     * inside its one segment.
     */
    private const string CONFIGURATION_SUBSCRIPTION = '#^/v1\.0(?:-alpha1)?/configuration/[^/]+/(?:subscribe|[^/]+/unsubscribe)$#';

    /**
     * Retries a call that is safe to repeat when no response arrived or the sidecar answered `503`. Service invocation,
     * actor calls, output bindings and configuration subscribe and unsubscribe calls are never retried: their HTTP
     * method does not describe their side effects.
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
                // A registration GET creates a sidecar subscription; a lost answer leaves one nobody can unsubscribe.
                // A repeated unsubscribe answers "does not exist", which would hide whether the first one ended it.
                && preg_match(self::CONFIGURATION_SUBSCRIPTION, $request->getUri()->getPath()) !== 1
                && ($failure instanceof ConnectException || $response?->getStatusCode() === 503)
                && self::rewindBody($request)
            ),
            static fn(int $attempt): int => min(100 * (2 ** ($attempt - 1)), 2000),
        );
    }

    private static function rewindBody(RequestInterface $request): bool
    {
        $body = $request->getBody();
        if (!$body->isSeekable()) {
            return false;
        }
        try {
            $body->rewind();
        } catch (\RuntimeException) {
            return false;
        }

        return true;
    }
}
