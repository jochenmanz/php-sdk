<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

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

    /** Paths of the sidecar, and without the version those of an app that hosts actors. */
    private const string EFFECTFUL_PATH = '#^/(?:v1\.0/)?(?:invoke|actors|bindings)/#';

    /**
     * Configuration registration and unsubscribe. Store names and IDs arrive percent-encoded, so an encoded slash stays
     * inside its one segment.
     */
    private const string CONFIGURATION_SUBSCRIPTION = '#^/v1\.0(?:-alpha1)?/configuration/[^/]+/(?:subscribe|[^/]+/unsubscribe)$#';

    /**
     * Retries idempotent calls that received no response or `503`. Service invocation, actor calls, output bindings,
     * and configuration register/unsubscribe calls are excluded because their HTTP method does not reflect their side
     * effects. Conditional writes (`If-Match`) retry only on `503` because a dropped connection may follow a request
     * cURL already transmitted.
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
        return (
            self::isIdempotent($request)
            // Retry only on 503 or a pre-response NetworkException; a ResponseException means the sidecar already began responding.
            && (
                $response?->getStatusCode() === 503
                || $failure instanceof NetworkException
                && self::mayArriveTwice($request)
            )
            && self::rewindBody($request)
        );
    }

    /**
     * Whether the sidecar may receive the request a second time after it may have executed it.
     */
    public static function mayArriveTwice(RequestInterface $request): bool
    {
        // A transmitted conditional write may have succeeded; repeating it could trigger a spurious conflict.
        return self::isIdempotent($request) && !$request->hasHeader('If-Match');
    }

    private static function isIdempotent(RequestInterface $request): bool
    {
        if (!in_array(strtoupper($request->getMethod()), self::IDEMPOTENT, true)) {
            return false;
        }
        // Evaluate the normalized path the sidecar will route so dot segments or double slashes cannot bypass exclusions.
        $path = UriNormalizer::normalize(
            $request->getUri(),
            UriNormalizer::DECODE_UNRESERVED_CHARACTERS
            | UriNormalizer::REMOVE_DOT_SEGMENTS
            | UriNormalizer::REMOVE_DUPLICATE_SLASHES,
        )->getPath();

        return !self::isEffectful($request, $path);
    }

    private static function isEffectful(RequestInterface $request, string $path): bool
    {
        return (
            // Invoked apps may have caused side effects before failing; only the caller knows if retry is safe.
            preg_match(self::EFFECTFUL_PATH, $path) === 1
            // HTTP service invocation also selects the target app via the dapr-app-id header or Basic Auth user.
            || $request->hasHeader('dapr-app-id')
            || self::hasBasicAuthAppId($request)
            // Registration GET creates a sidecar subscription (a lost response leaks it); retrying unsubscribe masks
            // whether the first attempt succeeded.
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
