<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Internal\TokenRequestOptions;
use Dapr\Client\Transport\GuzzleTransport;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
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
        [$stack, $polled] = self::stack($logger, $retries, $selectTimeout);

        return self::client(SidecarConfig::fromEnvironment()->httpEndpoint, $timeout, $connectTimeout, $stack, $polled);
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
        [$stack, $polled] = self::stack($logger, $retries, self::DEFAULT_SELECT_TIMEOUT);

        return self::client('http://localhost:' . $port, $timeout, $connectTimeout, $stack, $polled);
    }

    /**
     * The curl stack when cURL is usable, so the scheduler can poll it; otherwise the unpolled stack.
     *
     * @return array{HandlerStack, bool}
     */
    private static function stack(?LoggerInterface $logger, int $retries, float $selectTimeout): array
    {
        return (
            HandlerStacks::curlUsable()
                ? [HandlerStacks::polled($logger, $retries, $selectTimeout), true]
                : [HandlerStacks::unpolled($logger, $retries), false]
        );
    }

    private static function client(
        string $baseUri,
        ?float $timeout,
        float $connectTimeout,
        HandlerStack $stack,
        bool $polled,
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
        $config['handler'] = $stack;
        $config[GuzzleTransport::POLLED_OPTION] = $polled;

        return self::create($config);
    }

    public static function create(#[\SensitiveParameter] array $config): Client
    {
        return TokenRequestOptions::client($config, SidecarConfig::fromEnvironment()->apiToken);
    }
}
