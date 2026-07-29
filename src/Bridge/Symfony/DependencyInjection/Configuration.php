<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $builder = new TreeBuilder('dapr');

        $builder->getRootNode()
            ->children()
                ->scalarNode('http_port')
                    ->defaultValue('%env(default::DAPR_HTTP_PORT)%')
                    ->info('Dapr sidecar HTTP port')
                ->end()
                ->scalarNode('grpc_port')
                    ->defaultValue('%env(default::DAPR_GRPC_PORT)%')
                    ->info('Dapr sidecar gRPC port')
                ->end()
                ->scalarNode('log_level')
                    ->defaultValue('warning')
                    ->info('Log level for the Dapr logger')
                ->end()
                ->arrayNode('actors')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('class')->isRequired()->end()
                            ->scalarNode('type')->defaultNull()->end()
                        ->end()
                    ->end()
                    ->info('Registered actor classes')
                ->end()
                ->arrayNode('subscriptions')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('topic')->isRequired()->end()
                            ->scalarNode('pubsub_name')->isRequired()->end()
                            ->scalarNode('route')->defaultNull()->end()
                            ->arrayNode('metadata')
                                ->scalarPrototype()->end()
                            ->end()
                        ->end()
                    ->end()
                    ->info('Pub/sub subscriptions')
                ->end()
                ->arrayNode('pubsub')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('default')->defaultValue('pubsub')->end()
                    ->end()
                ->end()
                ->arrayNode('state')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('default_store')->defaultNull()->end()
                    ->end()
                ->end()
                ->arrayNode('actors_config')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('idle_timeout')->defaultNull()->end()
                        ->integerNode('scan_interval')->defaultNull()->end()
                        ->integerNode('drain_timeout')->defaultNull()->end()
                        ->booleanNode('drain_enabled')->defaultNull()->end()
                        ->integerNode('reminders_storage_partitions')->defaultNull()->end()
                        ->scalarNode('cache_class')->defaultValue('Dapr\Actors\Internal\Caches\FileCache')->end()
                        ->arrayNode('reentrant_config')
                            ->children()
                                ->integerNode('max_retries')->defaultValue(10)->end()
                                ->integerNode('min_interval_ms')->defaultValue(100)->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('transports')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('messenger')->defaultFalse()->info('Enable Dapr PubSub Messenger transport')->end()
                        ->booleanNode('lock_store')->defaultFalse()->info('Enable Dapr Lock store for Symfony Lock')->end()
                        ->booleanNode('cache')->defaultFalse()->info('Enable Dapr State store as Symfony Cache pool')->end()
                    ->end()
                ->end()
            ->end();

        return $builder;
    }
}
