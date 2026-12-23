<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Dapr\Client\SidecarConfig;
use Dapr\Client\Transport\CurlTransport;
use Dapr\Client\Transport\GrpcTransport;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final class TransportFactory
{
    public static function http(Container $app): CurlTransport
    {
        $config = ProviderSettings::repository($app);
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $port = $config->get('dapr.http_port');

        return new CurlTransport(
            // An explicit port is the app's own choice; otherwise the sidecar is found as every Dapr SDK does.
            SidecarConfig::fromEnvironment(is_string($port) || is_int($port) ? $port : null),
            ...self::timeouts($config),
            logger: $config->get('dapr.client.log_calls', false) === true ? $app->make(LoggerInterface::class) : null,
            retries: self::count('dapr.client.retries', $config->get('dapr.client.retries', 0)),
        );
    }

    /**
     * The client for the operations without an HTTP API.
     */
    public static function rpc(Container $app): GrpcTransport
    {
        return new GrpcTransport(
            SidecarConfig::fromEnvironment(),
            ...self::timeouts(ProviderSettings::repository($app)),
        );
    }

    /**
     * @return array{timeout: float|null, connectTimeout: float}
     *
     * @throws \InvalidArgumentException
     */
    private static function timeouts(Repository $config): array
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $timeout = $config->get('dapr.client.timeout', CurlTransport::DEFAULT_TIMEOUT);
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $connect = $config->get('dapr.client.connect_timeout', CurlTransport::DEFAULT_CONNECT_TIMEOUT);

        return [
            'timeout' => $timeout === null ? null : self::seconds('dapr.client.timeout', $timeout),
            'connectTimeout' => self::seconds('dapr.client.connect_timeout', $connect),
        ];
    }

    /**
     * A typo in the config must not silently drop the bound it sets.
     *
     * @throws \InvalidArgumentException
     */
    private static function seconds(string $key, mixed $value): float
    {
        if (!is_numeric($value) || (float) $value < 0) {
            throw new \InvalidArgumentException("{$key} must be a non-negative number of seconds");
        }

        return (float) $value;
    }

    /** @throws \InvalidArgumentException */
    private static function count(string $key, mixed $value): int
    {
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_int($count)) {
            throw new \InvalidArgumentException("{$key} must be a non-negative integer");
        }

        return $count;
    }
}
