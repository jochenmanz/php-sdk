<?php

declare(strict_types=1);

namespace Dapr\Client;

use Dapr\Client\Internal\HandlerStacks;
use Dapr\Client\Internal\TokenRequestOptions;
use Dapr\Client\Transport\GuzzleTransport;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Psr\Log\LoggerInterface;

class DaprHttpClient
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
        [$stack, $polled] = self::stack($logger, $retries, $selectTimeout);

        return self::client(SidecarConfig::fromEnvironment()->httpEndpoint, $timeout, $connectTimeout, $stack, $polled);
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
        [$stack, $polled] = self::stack($logger, $retries, self::DEFAULT_SELECT_TIMEOUT);

        return self::client('http://localhost:' . $port, $timeout, $connectTimeout, $stack, $polled);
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
