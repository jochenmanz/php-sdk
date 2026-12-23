<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\UriNormalizer;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * @internal
 */
final class IdempotentRetry
{
    private const array IDEMPOTENT = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];

    private const string EFFECTFUL_PATH = '#^/v1\.0/(?:invoke|actors|bindings)/#';

    /**
     * Configuration registration and unsubscribe. Store names and IDs arrive percent-encoded, so an encoded slash stays
     * inside its one segment.
     */
    private const string CONFIGURATION_SUBSCRIPTION = '#^/v1\.0(?:-alpha1)?/configuration/[^/]+/(?:subscribe|[^/]+/unsubscribe)$#';

    /**
     * Retries a call that is safe to repeat when no response arrived or the sidecar answered `503`. Service invocation,
     * actor calls, output bindings and configuration subscribe and unsubscribe calls are never retried: their HTTP
     * method does not describe their side effects. A conditional write (`If-Match`) is retried only after a
     * `503` or when no connection was made, so that it cannot have taken effect.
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
        // Judge the path the sidecar will route: a dot segment or a doubled slash must not hide an excluded prefix
        $path = UriNormalizer::normalize(
            $request->getUri(),
            UriNormalizer::DECODE_UNRESERVED_CHARACTERS
            | UriNormalizer::REMOVE_DOT_SEGMENTS
            | UriNormalizer::REMOVE_DUPLICATE_SLASHES,
        )->getPath();

        return (
            in_array(strtoupper($request->getMethod()), self::IDEMPOTENT, true)
            && !self::isEffectful($request, $path)
            // No response arrived: a refused, dropped or timed-out connection. A response that timed out while arriving
            // is a ResponseException, so the sidecar already served the call and it is not repeated.
            && (
                $response?->getStatusCode() === 503
                // A conditional write that was sent may have succeeded: its repeat would then compare against the
                // changed key and report a conflict that never was
                || $failure instanceof NetworkException
                && ($failure instanceof ConnectException || !$request->hasHeader('If-Match'))
            )
            && self::rewindBody($request)
        );
    }

    private static function isEffectful(RequestInterface $request, string $path): bool
    {
        return (
            // Application code may have acted before failing; only the caller knows whether it can repeat
            preg_match(self::EFFECTFUL_PATH, $path) === 1
            // HTTP service invocation also selects the target app via the dapr-app-id header or Basic Auth user
            || $request->hasHeader('dapr-app-id')
            || self::hasBasicAuthAppId($request)
            // A registration GET creates a sidecar subscription; a lost answer leaves one nobody can unsubscribe.
            // A repeated unsubscribe answers "does not exist", which would hide whether the first one ended it.
            || preg_match(self::CONFIGURATION_SUBSCRIPTION, $path) === 1
        );
    }

    private static function hasBasicAuthAppId(RequestInterface $request): bool
    {
        if (str_starts_with(strtolower(rawurldecode($request->getUri()->getUserInfo())), 'dapr-app-id:')) {
            return true;
        }

        return array_any($request->getHeader('Authorization'), static function (string $value): bool {
            $match = [];

            return (
                preg_match('/^\s*Basic\s+(\S+)\s*$/i', $value, $match) === 1
                && str_starts_with(strtolower((string) base64_decode($match[1], true)), 'dapr-app-id:')
            );
        });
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
