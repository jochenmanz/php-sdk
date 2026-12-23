<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriNormalizer;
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

    private function __construct() {}

    /**
     * Allows a repeat of idempotent calls that received no response or `503`. Service invocation, actor calls, output
     * bindings, and configuration register/unsubscribe calls are excluded because their HTTP method does not reflect
     * their side effects. Conditional writes (`If-Match`) may be repeated only after a `503` because a dropped
     * connection may follow a request cURL already transmitted.
     */
    public static function isAllowed(CurlRequest $request, ResponseInterface|DaprException $outcome): bool
    {
        $hasNotServed = $outcome instanceof ResponseInterface
            ? $outcome->getStatusCode() === 503
            // Any other failure means that the sidecar had begun to answer.
            : $outcome instanceof SidecarUnavailable && self::mayArriveTwice($request);

        return $hasNotServed && $request->isRepeatable() && self::isIdempotent($request);
    }

    /**
     * Whether the sidecar may receive the request a second time after it may have executed it.
     */
    public static function mayArriveTwice(CurlRequest $request): bool
    {
        // A transmitted conditional write may have succeeded; repeating it could trigger a spurious conflict.
        return $request->headers->get('if-match') === [] && self::isIdempotent($request);
    }

    private static function isIdempotent(CurlRequest $request): bool
    {
        return in_array($request->method, self::IDEMPOTENT, true) && !self::isEffectful($request);
    }

    private static function isEffectful(CurlRequest $request): bool
    {
        // The path as the sidecar will route it: dot segments, double slashes and needless encoding bypass nothing.
        $path = UriNormalizer::normalize(
            new Uri("http://sidecar{$request->path}"), // the endpoint may add a prefix, which its proxy removes
            UriNormalizer::DECODE_UNRESERVED_CHARACTERS
            | UriNormalizer::REMOVE_DOT_SEGMENTS
            | UriNormalizer::REMOVE_DUPLICATE_SLASHES,
        )->getPath();

        return (
            // Invoked apps may have caused side effects before failing; only the caller knows if retry is safe.
            preg_match(self::EFFECTFUL_PATH, $path) === 1
            // HTTP service invocation also selects the target app via the dapr-app-id header or Basic Auth user.
            || $request->headers->get('dapr-app-id') !== []
            || self::hasBasicAuthAppId($request)
            // Registration GET creates a sidecar subscription (a lost response leaks it); retrying unsubscribe masks
            // whether the first attempt succeeded.
            || preg_match(self::CONFIGURATION_SUBSCRIPTION, $path) === 1
        );
    }

    private static function hasBasicAuthAppId(CurlRequest $request): bool
    {
        if (str_starts_with(strtolower(rawurldecode(new Uri($request->url)->getUserInfo())), 'dapr-app-id:')) {
            return true;
        }

        return array_any($request->headers->get('authorization'), static function (string $value): bool {
            $match = [];

            return (
                preg_match('/^\s*Basic\s+(\S+)\s*$/i', $value, $match) === 1
                && str_starts_with(strtolower((string) base64_decode($match[1], true)), 'dapr-app-id:')
            );
        });
    }
}
