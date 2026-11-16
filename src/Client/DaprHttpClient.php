<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Internal\IdempotentRetry;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Builds the Guzzle client the handlers share. Every client sends `DAPR_API_TOKEN` when it is set.
 */
class DaprHttpClient
{
    /** Seconds to wait for the connection to the sidecar; the sidecar is local, so this only trips when it is down. */
    public const float DEFAULT_CONNECT_TIMEOUT = 5.0;

    /** Seconds a whole call may take by default. Streams (configuration subscriptions) are exempt. */
    public const float DEFAULT_TIMEOUT = 60.0;

    /**
     * The client for this app's sidecar, located like every Dapr SDK does: `DAPR_HTTP_ENDPOINT` when set (such as
     * `https://dapr.example.com:443`), otherwise `http://localhost:` plus `DAPR_HTTP_PORT` (default 3500).
     *
     * @param ?float $timeout seconds a whole call may take; null waits as long as the sidecar needs
     * @param ?LoggerInterface $logger receives one debug line per sidecar call: method, path, status and duration
     * @param int $retries retries of an idempotent call that got no response or a `503`, with exponential backoff
     */
    public static function fromEnvironment(
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
    ): Client {
        return self::client(
            SidecarConfig::fromEnvironment()->httpEndpoint,
            $timeout,
            $connectTimeout,
            $logger,
            $retries,
        );
    }

    /**
     * The client for a sidecar on localhost: no redirects, JSON in and out.
     *
     * @param string|int|null $httpPort Dapr's default, 3500, when null or empty: an unset `DAPR_HTTP_PORT` arrives as
     *                                  either
     * @param ?float $timeout seconds a whole call may take; null for no limit
     * @param ?LoggerInterface $logger receives one debug line per sidecar call
     * @param int $retries retries of an idempotent call that got no response or a `503`, with exponential backoff
     */
    public static function sidecar(
        string|int|null $httpPort = null,
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
    ): Client {
        $port = $httpPort === null || $httpPort === '' ? '3500' : (string) $httpPort;

        return self::client('http://localhost:' . $port, $timeout, $connectTimeout, $logger, $retries);
    }

    private static function client(
        string $baseUri,
        ?float $timeout,
        float $connectTimeout,
        ?LoggerInterface $logger,
        int $retries,
    ): Client {
        $config = [
            'base_uri' => $baseUri,
            'allow_redirects' => false,
            'connect_timeout' => $connectTimeout,
            'headers' => [
                'User-Agent' => 'DaprPHPSDK/v2.0',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ];
        if ($timeout !== null) {
            $config['timeout'] = $timeout;
        }
        if ($logger !== null || $retries > 0) {
            $stack = HandlerStack::create();
            if ($retries > 0) {
                $stack->push(IdempotentRetry::middleware($retries), 'dapr_retry');
            }
            if ($logger !== null) {
                $stack->push(self::logging($logger), 'dapr_log');
            }
            $config['handler'] = $stack;
        }

        return self::create($config);
    }

    /**
     * @return callable(callable): callable
     */
    private static function logging(LoggerInterface $logger): callable
    {
        return static fn(callable $next): callable => static function (RequestInterface $request, array $options) use (
            $next,
            $logger,
        ): PromiseInterface {
            $started = hrtime(true);
            $context = static fn(?int $status): array => [
                'method' => $request->getMethod(),
                // The path only: query values (state metadata, configuration keys) stay out of the logs
                'uri' => $request->getUri()->getPath(),
                'status' => $status,
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
            ];

            /** @var PromiseInterface $promise */
            $promise = $next($request, $options);

            return $promise->then(static function (ResponseInterface $response) use (
                $logger,
                $context,
            ): ResponseInterface {
                $logger->debug(
                    'Dapr {method} {uri} answered {status} in {ms} ms',
                    $context($response->getStatusCode()),
                );

                return $response;
            }, static function (\Throwable $reason) use ($logger, $context): never {
                $logger->debug('Dapr {method} {uri} failed after {ms} ms: {error}', [
                    ...$context(null),
                    'error' => $reason->getMessage(),
                ]);

                throw $reason;
            });
        };
    }

    public static function create(array $config): Client
    {
        $token = SidecarConfig::fromEnvironment()->apiToken;
        if ($token !== null) {
            if (array_key_exists('headers', $config) && $config['headers'] !== null && !is_array($config['headers'])) {
                throw new \TypeError('Guzzle headers must be an array or null.');
            }

            // @mago-expect analysis:mixed-argument — array_change_key_case preserves integer keys, which Guzzle's header config shape allows.
            $headers = array_change_key_case($config['headers'] ?? [], CASE_LOWER);
            $headers['dapr-api-token'] = $token;
            $config['headers'] = $headers;
        }

        // @mago-expect analysis:less-specific-nested-argument-type — Guzzle config is intentionally passed through from the public array parameter.
        return new Client($config);
    }
}
