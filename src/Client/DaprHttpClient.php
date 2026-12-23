<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Internal\TokenRequestOptions;
use Dapr\Client\Transport\GuzzleTransport;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Psr\Log\LoggerInterface;

final class DaprHttpClient
{
    public const float DEFAULT_CONNECT_TIMEOUT = 5.0;

    /** Default total call timeout in seconds. Streams (configuration subscriptions) are exempt. */
    public const float DEFAULT_TIMEOUT = 60.0;

    /**
     * Maximum seconds a scheduler poll waits for network readiness. Guzzle's 1 s default delays wake-ups and starves
     * host event loops.
     */
    public const float DEFAULT_SELECT_TIMEOUT = 0.02;

    /**
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param int $retries retry count for idempotent calls on missing response or `503` with exponential backoff
     * @param float $selectTimeout max seconds a scheduler poll waits (`0` returns immediately for host-loop timers)
     */
    public static function fromEnvironment(
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
        float $selectTimeout = self::DEFAULT_SELECT_TIMEOUT,
    ): Client {
        return self::forSidecar(
            SidecarConfig::fromEnvironment(),
            $timeout,
            $connectTimeout,
            $logger,
            $retries,
            $selectTimeout,
        );
    }

    /**
     * Uses the HTTP endpoint and the API token of `$sidecar` instead of the environment's.
     *
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param int $retries retry count for idempotent calls on missing response or `503` with exponential backoff
     * @param float $selectTimeout max seconds a scheduler poll waits (`0` returns immediately for host-loop timers)
     */
    // @mago-expect lint:excessive-parameter-list — optional named settings, as in fromEnvironment()
    public static function forSidecar(
        SidecarConfig $sidecar,
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
        float $selectTimeout = self::DEFAULT_SELECT_TIMEOUT,
    ): Client {
        return self::client($sidecar, $timeout, $connectTimeout, self::stack($logger, $retries, $selectTimeout));
    }

    /**
     * @param string|int|null $httpPort defaults to `3500` when `null` or empty (unset `DAPR_HTTP_PORT`)
     * @param ?float $timeout total call timeout in seconds (`null` for no limit)
     * @param int $retries retry count for idempotent calls on missing response or `503` with exponential backoff
     */
    public static function sidecar(
        string|int|null $httpPort = null,
        ?float $timeout = self::DEFAULT_TIMEOUT,
        float $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        ?LoggerInterface $logger = null,
        int $retries = 0,
    ): Client {
        $port = $httpPort === null || $httpPort === '' ? '3500' : (string) $httpPort;
        $sidecar = new SidecarConfig("http://localhost:{$port}", SidecarConfig::fromEnvironment()->apiToken);

        return self::forSidecar($sidecar, $timeout, $connectTimeout, $logger, $retries);
    }

    /**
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

    /**
     * @param array{HandlerStack, bool} $stack
     */
    private static function client(SidecarConfig $sidecar, ?float $timeout, float $connectTimeout, array $stack): Client
    {
        $config = [
            'base_uri' => $sidecar->httpEndpoint,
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
        [$config['handler'], $config[GuzzleTransport::POLLED_OPTION]] = $stack;

        return TokenRequestOptions::client($config, $sidecar->apiToken);
    }

    /**
     * Builds a client from any Guzzle configuration, and adds the `DAPR_API_TOKEN` if there is one.
     *
     * @param array<string, mixed> $config options of the Guzzle client
     */
    public static function create(#[\SensitiveParameter] array $config): Client
    {
        return TokenRequestOptions::client($config, SidecarConfig::fromEnvironment()->apiToken);
    }
}
