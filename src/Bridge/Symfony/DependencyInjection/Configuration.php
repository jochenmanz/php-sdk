<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use DateInterval;
use Exception;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $builder = new TreeBuilder('dapr');

        $builder
            ->getRootNode()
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
            ->append($this->actors())
            ->append($this->subscriptions())
            ->append($this->bindings())
            ->append($this->jobs())
            ->arrayNode('pubsub')
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('default')
            ->defaultValue('pubsub')
            ->end()
            ->end()
            ->end()
            ->arrayNode('state')
            ->addDefaultsIfNotSet()
            ->children()
            ->scalarNode('default_store')
            ->defaultNull()
            ->end()
            ->end()
            ->end()
            ->append($this->actorsConfig())
            ->arrayNode('transports')
            ->addDefaultsIfNotSet()
            ->children()
            ->booleanNode('messenger')
            ->defaultFalse()
            ->info('Enable Dapr PubSub Messenger transport')
            ->end()
            ->booleanNode('lock_store')
            ->defaultFalse()
            ->info('Enable Dapr Lock store for Symfony Lock')
            ->end()
            ->booleanNode('cache')
            ->defaultFalse()
            ->info('Enable Dapr State store as Symfony Cache pool')
            ->end()
            ->end()
            ->end()
            ->end();

        return $builder;
    }

    private function actors(): ArrayNodeDefinition
    {
        $actors = new ArrayNodeDefinition('actors');
        $actors->info('Actor classes');

        $actor = $actors->arrayPrototype();
        // @mago-expect analysis:method-access-on-null — the builder's nested end() parents are not modelled by its types
        $actor
            ->children()
            ->scalarNode('class')
            ->isRequired()
            ->cannotBeEmpty()
            ->validate()
            ->ifTrue(
                static fn(mixed $class): bool => (
                    !is_string($class) || !(class_exists($class) || interface_exists($class))
                ),
            )
            ->thenInvalid('Actor class %s does not exist.')
            ->end()
            ->end()
            ->scalarNode('type')
            ->defaultNull()
            ->info('Dapr actor type; defaults to the short name of the class')
            ->end();
        $actor
            ->validate()
            ->always(static function (array $configured): array {
                // basename() reads the short class name after the last separator
                $configured['type'] ??= basename(str_replace('\\', '/', (string) $configured['class']));

                return $configured;
            });
        $actors
            ->validate()
            ->always(static function (array $configured): array {
                /** @var list<array{class: string, type: string}> $configured */
                $types = array_count_values(array_column($configured, 'type'));
                $duplicate = array_find_key($types, static fn(int $count): bool => $count > 1);

                return $duplicate === null
                    ? $configured
                    : throw new InvalidConfigurationException(
                        "Actor type \"{$duplicate}\" is configured for more than one class.",
                    );
            });

        return $actors;
    }

    private function actorsConfig(): ArrayNodeDefinition
    {
        $actorsConfig = new ArrayNodeDefinition('actors_config');
        // @mago-expect analysis:method-access-on-null — the builder's nested end() parents are not modelled by its types
        $actorsConfig
            ->addDefaultsIfNotSet()
            ->children()
            ->append($this->duration('idle_timeout'))
            ->append($this->duration('scan_interval'))
            ->append($this->duration('drain_timeout'))
            ->booleanNode('drain_enabled')
            ->defaultNull()
            ->end()
            ->integerNode('reminders_storage_partitions')
            ->defaultNull()
            ->min(1)
            ->end()
            ->scalarNode('cache_class')
            ->defaultValue('Dapr\Actors\Internal\Caches\FileCache')
            ->validate()
            ->ifTrue(static fn(mixed $class): bool => !is_string($class) || !class_exists($class))
            ->thenInvalid('Cache class %s does not exist.')
            ->end()
            ->end()
            ->arrayNode('reentrancy')
            ->addDefaultsIfNotSet()
            ->info('Actor reentrancy, as the sidecar reads it from /dapr/config')
            ->children()
            ->booleanNode('enabled')
            ->defaultFalse()
            ->end()
            ->integerNode('max_stack_depth')
            ->defaultNull()
            ->min(1)
            ->end()
            ->end()
            ->end();

        return $actorsConfig;
    }

    private function subscriptions(): ArrayNodeDefinition
    {
        $subscriptions = new ArrayNodeDefinition('subscriptions');
        // @mago-expect analysis:method-access-on-null — the builder's nested end() parents are not modelled by its types
        $subscriptions
            ->info('Pub/sub subscriptions. Without a handler a subscription is only declared in /dapr/subscribe.')
            ->arrayPrototype()
            ->children()
            ->scalarNode('pubsub_name')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('topic')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('route')
            ->defaultNull()
            ->info('Delivery path; defaults to /dapr/pubsub/{pubsub_name}/{topic}')
            ->end()
            ->scalarNode('handler')
            ->defaultNull()
            ->info('Service ID of a TopicHandler')
            ->end()
            ->arrayNode('metadata')
            ->useAttributeAsKey('name')
            ->scalarPrototype()
            ->end()
            ->end()
            ->scalarNode('dead_letter_topic')
            ->defaultNull()
            ->end()
            ->arrayNode('bulk')
            ->canBeEnabled()
            ->info('Bulk subscribe; the sidecar delivers batches to the route when this block is present')
            ->children()
            ->integerNode('max_messages_count')
            ->defaultNull()
            ->min(1)
            ->end()
            ->integerNode('max_await_duration_ms')
            ->defaultNull()
            ->min(1)
            ->end()
            ->end()
            ->end()
            ->end();

        return $subscriptions;
    }

    private function bindings(): ArrayNodeDefinition
    {
        $bindings = new ArrayNodeDefinition('bindings');
        $bindings
            ->info('Input bindings')
            ->arrayPrototype()
            ->children()
            ->scalarNode('name')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('handler')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('Service ID of an InputBindingHandler')
            ->end()
            ->scalarNode('route')
            ->defaultNull()
            ->info('Defaults to /{name}')
            ->end()
            ->end();

        return $bindings;
    }

    private function jobs(): ArrayNodeDefinition
    {
        $jobs = new ArrayNodeDefinition('jobs');
        $jobs
            ->info("Job handlers; the name '*' handles every job without a handler of its own")
            ->arrayPrototype()
            ->children()
            ->scalarNode('name')
            ->isRequired()
            ->cannotBeEmpty()
            ->end()
            ->scalarNode('handler')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('Service ID of a JobHandler')
            ->end()
            ->end();

        return $jobs;
    }

    private function duration(string $name): ScalarNodeDefinition
    {
        $node = new ScalarNodeDefinition($name);
        $node
            ->defaultNull()
            ->info('Integer seconds or an ISO 8601 duration such as PT30S; months and years are not allowed')
            ->validate()
            ->ifTrue(static fn(mixed $value): bool => $value !== null && !self::isDuration($value))
            ->thenInvalid('%s is not a positive number of seconds or an ISO 8601 duration without months or years.');

        // @mago-expect analysis:less-specific-nested-return-statement — the node's value type parameter is not inferred
        return $node;
    }

    private static function isDuration(mixed $value): bool
    {
        if (is_int($value)) {
            return $value > 0;
        }

        if (!is_string($value)) {
            return false;
        }

        try {
            $interval = new DateInterval($value);
        } catch (Exception) {
            return false;
        }

        return !$interval->y && !$interval->m;
    }
}
