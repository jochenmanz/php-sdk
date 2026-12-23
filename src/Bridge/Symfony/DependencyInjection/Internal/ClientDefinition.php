<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use Dapr\Client\DaprHttpClient;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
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

        self::configureTimeouts($definition, $client);
        $definition->setArgument('$retries', $client['retries'])->setArgument(
            '$logger',
            $client['log_calls'] ? new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE) : null,
        );
    }

    /**
     * @param array{timeout: float, connect_timeout: float, ...} $client
     */
    public static function configureTimeouts(Definition $definition, array $client): void
    {
        $definition->setArgument('$timeout', $client['timeout'] > 0 ? $client['timeout'] : null)->setArgument(
            '$connectTimeout',
            $client['connect_timeout'],
        );
    }
}
