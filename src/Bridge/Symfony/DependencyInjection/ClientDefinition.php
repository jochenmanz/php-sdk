<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\Client\DaprHttpClient;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Points the Guzzle client definition at the sidecar. An explicit `http_port` is the app's own choice for a sidecar on
 * localhost; without one the sidecar is found as every Dapr SDK does (`DAPR_HTTP_ENDPOINT`, then `DAPR_HTTP_PORT`).
 *
 * @internal
 */
final class ClientDefinition
{
    /**
     * @param array{timeout: float, connect_timeout: float, retries: int, log_calls: bool} $client
     */
    public static function configure(Definition $definition, string|int|null $httpPort, array $client): void
    {
        $definition->setFactory([DaprHttpClient::class, $httpPort === null ? 'fromEnvironment' : 'sidecar']);
        if ($httpPort !== null) {
            $definition->setArgument('$httpPort', $httpPort);
        }

        $definition
            ->setArgument('$timeout', $client['timeout'] > 0 ? $client['timeout'] : null)
            ->setArgument('$connectTimeout', $client['connect_timeout'])
            ->setArgument('$retries', $client['retries'])
            ->setArgument(
                '$logger',
                $client['log_calls']
                    ? new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE)
                    : null,
            );
    }
}
