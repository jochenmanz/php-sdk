<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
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
        // @mago-expect analysis:less-specific-nested-argument-type — Guzzle types the next handler as a bare callable
        return static fn(callable $next): callable => self::wrap($next, $retries);
    }

    /**
     * @param callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed> $next
     *
     * @return callable(RequestInterface, array<array-key, mixed>): PromiseInterface<ResponseInterface, mixed>
     */
    private static function wrap(callable $next, int $retries): callable
    {
        return static fn(RequestInterface $request, array $options): PromiseInterface => new RetryingCall(
            $next,
            $request,
            $options,
            static fn(int $retried, ?ResponseInterface $response, ?\Throwable $failure): bool => $retried < $retries
            && self::isRetryable($request, $response, $failure),
        )->start();
    }

    private static function isRetryable(
        RequestInterface $request,
        ?ResponseInterface $response,
        ?\Throwable $failure,
    ): bool {
        $path = $request->getUri()->getPath();

        return (
            in_array(strtoupper($request->getMethod()), self::IDEMPOTENT, true)
            // Application code may have acted before failing; only the caller knows whether it can repeat
            && !str_starts_with($path, '/v1.0/invoke/')
            && !str_starts_with($path, '/v1.0/actors/')
            && !str_starts_with($path, '/v1.0/bindings/')
            // A registration GET creates a sidecar subscription; a lost answer leaves one nobody can unsubscribe.
            // A repeated unsubscribe answers "does not exist", which would hide whether the first one ended it.
            && preg_match(self::CONFIGURATION_SUBSCRIPTION, $path) !== 1
            && ($failure instanceof ConnectException || $response?->getStatusCode() === 503)
            && self::rewindBody($request)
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
