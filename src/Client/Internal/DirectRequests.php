<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\ProxyEnv;
use GuzzleHttp\Psr7\Uri;

/**
 * Decides which calls {@see DirectCalls} may send, and prepares them the way the given Guzzle client would: the same
 * URL, headers and time limits. It leaves every other call to that client by returning `null`.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — one condition per kind of call that needs Guzzle
final readonly class DirectRequests
{
    private const array METHODS = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'];

    /** What needs no encoding in a path; a query may also contain question marks. */
    private const string PATH = '#^/(?!/)(?:[a-zA-Z0-9_\-.~!$&\'()*+,;=:@/]|%[0-9A-Fa-f]{2})*$#D';
    private const string QUERY = '#^(?:[a-zA-Z0-9_\-.~!$&\'()*+,;=:@/?]|%[0-9A-Fa-f]{2})*$#D';

    /** A host name or address that no URL parser reads differently. */
    private const string HOST = '/^(?:[a-z0-9_-]+(?:\.[a-z0-9_-]+)*|\[[0-9a-f:.]+\])$/Di';

    /** Guzzle streams larger bodies, and lets the sidecar refuse them before they are sent. */
    private const int LARGE_BODY = 1_000_000;

    /** In seconds; cURL takes milliseconds in 32 bits. */
    private const float LONGEST_TIMEOUT = 2_000_000.0;

    private function __construct(
        private string $origin,
        private HeaderFields $headers,
        private int $timeout,
        private int $connectTimeout,
    ) {}

    /**
     * @return self|null `null` when the client uses TLS, a proxy or anything else that needs Guzzle for every call
     */
    public static function like(Client $client): ?self
    {
        // @mago-expect analysis:mixed-assignment — client options are untyped; checked right below
        $uri = $client->getConfig('base_uri');
        $headers = HeaderFields::none()->with($client->getConfig('headers') ?? []);
        $timeout = self::milliseconds($client->getConfig('timeout') ?? 0.0);
        $connectTimeout = self::milliseconds($client->getConfig('connect_timeout'));
        if (!$uri instanceof Uri || $headers === null || $timeout === null || $connectTimeout === null) {
            return null;
        }

        // cURL takes 0 for its default connect timeout, Guzzle for none.
        return $connectTimeout > 0
        && self::isPlain($uri)
        && !ProxyEnv::resolveProxySelection($uri, $client->getConfig('proxy'))->hasProxy()
            ? new self("http://{$uri->getAuthority()}", $headers, $timeout, $connectTimeout)
            : null;
    }

    private static function isPlain(Uri $uri): bool
    {
        return (
            $uri->getScheme() === 'http'
            && $uri->getUserInfo() === ''
            && preg_match(self::HOST, $uri->getHost()) === 1
        );
    }

    /**
     * @param array<string, mixed> $options as in {@see \Dapr\Client\Transport\SidecarTransport::request()}
     */
    public function prepare(string $method, string $path, #[\SensitiveParameter] array $options): ?DirectRequest
    {
        // @mago-expect analysis:mixed-assignment — options are untyped here; checked right below
        $body = $options['body'] ?? '';
        $query = self::query($options['query'] ?? '');
        $headers = $this->headers->with($options['headers'] ?? []);
        if (
            $query === null
            || $headers === null
            || !is_string($body)
            || strlen($body) >= self::LARGE_BODY
            || ($options['stream'] ?? false) === true
            || !in_array($method, self::METHODS, true)
            || preg_match(self::PATH, $path) !== 1
            || str_contains($path, '/.') // Guzzle resolves dot segments
        ) {
            return null;
        }
        $url = $this->origin . $path . ($query === '' ? '' : "?{$query}");

        return new DirectRequest($method, $url, $path, $headers, $body, $this->timeout, $this->connectTimeout);
    }

    private static function query(mixed $query): ?string
    {
        if (is_array($query)) {
            return array_all($query, static fn(mixed $value): bool => is_string($value) || is_int($value))
                ? http_build_query($query, '', '&', PHP_QUERY_RFC3986)
                : null;
        }

        return is_string($query) && preg_match(self::QUERY, $query) === 1 ? $query : null;
    }

    /**
     * @return int|null `null` for a value that Guzzle rejects
     */
    private static function milliseconds(mixed $seconds): ?int
    {
        if (!is_float($seconds) || $seconds < 0 || $seconds > self::LONGEST_TIMEOUT) {
            return null;
        }
        $milliseconds = (int) ($seconds * 1000);

        return $milliseconds === 0 && $seconds > 0 ? null : $milliseconds;
    }
}
