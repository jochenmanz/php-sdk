<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Internal\CurlTicker;
use Dapr\Client\Internal\IdempotentRetry;
use Dapr\Client\Internal\TokenRequestOptions;
use Dapr\Concurrency\Scheduler;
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
     * Seconds one scheduler poll may block waiting for the network. Guzzle's own default of one second delays a
     * wake-up and starves a host event loop.
     */
    public const float DEFAULT_SELECT_TIMEOUT = 0.02;

    /**
     * The client for this app's sidecar, located like every Dapr SDK does: `DAPR_HTTP_ENDPOINT` when set (such as
     * `https://dapr.example.com:443`), otherwise `http://localhost:` plus `DAPR_HTTP_PORT` (default 3500).
     *
     * @param ?float $timeout seconds a whole call may take; null waits as long as the sidecar needs
     * @param ?LoggerInterface $logger receives one debug line per sidecar call: method, path, status and duration
     * @param int $retries retries of an idempotent call that got no response or a `503`, with exponential backoff
     * @param float $selectTimeout seconds one scheduler poll may block; 0 never blocks (for a host loop's timer)
     */
    public static function fromEnvironment(
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
        float $selectTimeout = self::DEFAULT_SELECT_TIMEOUT,
    ): Client {
        return self::client(
            SidecarConfig::forHttp()->httpEndpoint,
            $timeout,
            $connectTimeout,
            $logger,
            $retries,
            $selectTimeout,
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
     * @param float $selectTimeout seconds one scheduler poll may block; 0 never blocks (for a host loop's timer)
     */
    public static function sidecar(
        string|int|null $httpPort = null,
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
        float $selectTimeout = self::DEFAULT_SELECT_TIMEOUT,
    ): Client {
        $port = $httpPort === null || $httpPort === '' ? '3500' : (string) $httpPort;

        return self::client('http://localhost:' . $port, $timeout, $connectTimeout, $logger, $retries, $selectTimeout);
    }

    private static function client(
        string $baseUri,
        ?float $timeout,
        float $connectTimeout,
        ?LoggerInterface $logger,
        int $retries,
        float $selectTimeout,
    ): Client {
        // The SDK owns the cURL handle so that the scheduler can poll it while tasks wait
        $ticker = new CurlTicker($selectTimeout);
        Scheduler::get()->attach($ticker);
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
        $stack = HandlerStack::create($ticker->handler());
        if ($logger !== null) {
            $stack->push(self::logging($logger), 'dapr_log');
        }
        if ($retries > 0) {
            $stack->push(IdempotentRetry::middleware($retries), 'dapr_retry');
        }
        $config['handler'] = $stack;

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
                    'error' => $reason::class,
                ]);

                throw $reason;
            });
        };
    }

    public static function create(#[\SensitiveParameter] array $config): Client
    {
        return TokenRequestOptions::client($config, SidecarConfig::forHttp()->apiToken);
    }
}
