<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Client\DaprHttpClient;
use GuzzleHttp\Client;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;

/**
 * Builds the Guzzle client behind the Dapr transport from the `dapr.client.*` and `dapr.http_port` config.
 *
 * @internal
 */
final class HttpClientFactory
{
    public static function create(Container $app): Client
    {
        $config = ProviderSettings::repository($app);
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $timeout = $config->get('dapr.client.timeout', DaprHttpClient::DEFAULT_TIMEOUT);
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $connect = $config->get('dapr.client.connect_timeout', DaprHttpClient::DEFAULT_CONNECT_TIMEOUT);
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $retries = $config->get('dapr.client.retries', 0);

        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
        $port = $config->get('dapr.http_port');
        $options = [
            'timeout' => is_numeric($timeout) ? (float) $timeout : null,
            'connectTimeout' => is_numeric($connect) ? (float) $connect : DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
            'logger' => $config->get('dapr.client.log_calls', false) === true
                ? $app->make(LoggerInterface::class)
                : null,
            'retries' => is_int($retries) ? $retries : 0,
        ];

        // An explicit port is the app's own choice; otherwise the sidecar is found as every Dapr SDK does.
        return is_string($port) && $port !== '' || is_int($port)
            ? DaprHttpClient::sidecar($port, ...$options)
            : DaprHttpClient::fromEnvironment(...$options);
    }
}
