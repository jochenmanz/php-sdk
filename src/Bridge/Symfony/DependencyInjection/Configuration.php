<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use DateInterval;
use Exception;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

class Configuration implements ConfigurationInterface
{
    #[\Override]
    public function getConfigTreeBuilder(): TreeBuilder
    {
        /** @var TreeBuilder<'array'> $builder */
        $builder = new TreeBuilder('dapr', 'array');

        /** @var ArrayNodeDefinition $root */
        $root = $builder->getRootNode();
        /** @var NodeBuilder $children */
        $children = $root->children();

        $httpPort = $children->scalarNode('http_port');
        $httpPort->defaultNull();
        $httpPort->info(
            'Dapr sidecar HTTP port on localhost; leave unset to use DAPR_HTTP_ENDPOINT, then DAPR_HTTP_PORT',
        );

        $client = $children->arrayNode('client');
        $client->addDefaultsIfNotSet();
        $client->info('How the client reaches the sidecar');
        $clientChildren = $client->children();
        $timeout = $clientChildren->floatNode('timeout');
        $timeout->defaultValue(60.0)->min(0);
        $timeout->info('Seconds a whole call may take; 0 for no limit');
        $connectTimeout = $clientChildren->floatNode('connect_timeout');
        $connectTimeout->defaultValue(5.0)->min(0);
        $connectTimeout->info('Seconds to wait for the connection to the sidecar');
        $retries = $clientChildren->integerNode('retries');
        $retries->defaultValue(0)->min(0);
        $retries->info('Retries of idempotent calls that got no response or a 503');
        $logCalls = $clientChildren->booleanNode('log_calls');
        $logCalls->defaultFalse();
        $logCalls->info('Log every sidecar call at debug level through the logger service');

        $grpcPort = $children->scalarNode('grpc_port');
        $grpcPort->defaultValue('%env(default::DAPR_GRPC_PORT)%');
        $grpcPort->info('Dapr sidecar gRPC port');

        $logLevel = $children->scalarNode('log_level');
        $logLevel->defaultValue('warning');
        $logLevel->info('Log level for the Dapr logger');

        $children->append($this->actors());

        $proxies = $children->arrayNode('actor_proxies');
        $proxies->info('Actor interfaces called through ActorProxy; cache:warmup generates their proxy classes');
        $proxy = $proxies->scalarPrototype();
        $proxy
            ->validate()
            ->ifTrue(static fn(mixed $interface): bool => !is_string($interface) || !interface_exists($interface))
            ->thenInvalid('Actor proxy interface %s does not exist.');
        $children->append($this->subscriptions());
        $children->append($this->bindings());
        $children->append($this->jobs());

        $pubsub = $children->arrayNode('pubsub');
        $pubsub->addDefaultsIfNotSet();
        $pubsubDefault = $pubsub->children()->scalarNode('default');
        $pubsubDefault->defaultValue('pubsub');

        $state = $children->arrayNode('state');
        $state->addDefaultsIfNotSet();
        $defaultStore = $state->children()->scalarNode('default_store');
        $defaultStore->defaultNull();

        $children->append($this->actorsConfig());

        $transports = $children->arrayNode('transports');
        $transports->addDefaultsIfNotSet();
        $transportChildren = $transports->children();
        $messenger = $transportChildren->booleanNode('messenger');
        $messenger->defaultFalse();
        $messenger->info('Enable Dapr PubSub Messenger transport');
        $lockStore = $transportChildren->booleanNode('lock_store');
        $lockStore->defaultFalse();
        $lockStore->info('Enable Dapr Lock store for Symfony Lock');
        $cache = $transportChildren->booleanNode('cache');
        $cache->defaultFalse();
        $cache->info('Enable Dapr State store as Symfony Cache pool');

        return $builder;
    }

    private function actors(): ArrayNodeDefinition
    {
        $actors = new ArrayNodeDefinition('actors');
        $actors->info('Actor classes');

        $actor = $actors->arrayPrototype();
        /** @var NodeBuilder $actorChildren */
        $actorChildren = $actor->children();
        $class = $actorChildren->scalarNode('class');
        $class->isRequired();
        $class->cannotBeEmpty();
        $class
            ->validate()
            ->ifTrue(
                static fn(mixed $class): bool => (
                    !is_string($class) || !(class_exists($class) || interface_exists($class))
                ),
            )
            ->thenInvalid('Actor class %s does not exist.');
        $type = $actorChildren->scalarNode('type');
        $type->defaultNull();
        $type->info('Dapr actor type; defaults to the short name of the class');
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
        $actorsConfig->addDefaultsIfNotSet();
        /** @var NodeBuilder $children */
        $children = $actorsConfig->children();
        $children->append($this->duration('idle_timeout'));
        $children->append($this->duration('scan_interval'));
        $children->append($this->duration('drain_timeout'));
        $drainEnabled = $children->booleanNode('drain_enabled');
        $drainEnabled->defaultNull();
        $partitions = $children->integerNode('reminders_storage_partitions');
        $partitions->defaultNull();
        $partitions->min(1);
        $cacheClass = $children->scalarNode('cache_class');
        $cacheClass->defaultValue('Dapr\Actors\Cache\MemoryCache');
        $cacheClass
            ->validate()
            ->ifTrue(static fn(mixed $class): bool => !is_string($class) || !class_exists($class))
            ->thenInvalid('Cache class %s does not exist.');

        $reentrancy = $children->arrayNode('reentrancy');
        $reentrancy->addDefaultsIfNotSet();
        $reentrancy->info('Actor reentrancy, as the sidecar reads it from /dapr/config');
        $reentrancyChildren = $reentrancy->children();
        $enabled = $reentrancyChildren->booleanNode('enabled');
        $enabled->defaultFalse();
        $maxStackDepth = $reentrancyChildren->integerNode('max_stack_depth');
        $maxStackDepth->defaultNull();
        $maxStackDepth->min(1);

        return $actorsConfig;
    }

    private function subscriptions(): ArrayNodeDefinition
    {
        $subscriptions = new ArrayNodeDefinition('subscriptions');
        $subscriptions->info(
            'Pub/sub subscriptions. Without a handler a subscription is only declared in /dapr/subscribe.',
        );
        $subscription = $subscriptions->arrayPrototype();
        /** @var NodeBuilder $children */
        $children = $subscription->children();
        $pubsubName = $children->scalarNode('pubsub_name');
        $pubsubName->isRequired();
        $pubsubName->cannotBeEmpty();
        $topic = $children->scalarNode('topic');
        $topic->isRequired();
        $topic->cannotBeEmpty();
        $route = $children->scalarNode('route');
        $route->defaultNull();
        $route->info('Delivery path; defaults to /dapr/pubsub/{pubsub_name}/{topic}');
        $handler = $children->scalarNode('handler');
        $handler->defaultNull();
        $handler->info('Service ID of a TopicHandler');
        $metadata = $children->arrayNode('metadata');
        $metadata->useAttributeAsKey('name');
        $metadata->scalarPrototype();
        $deadLetterTopic = $children->scalarNode('dead_letter_topic');
        $deadLetterTopic->defaultNull();
        $bulk = $children->arrayNode('bulk');
        $bulk->canBeEnabled();
        $bulk->info('Bulk subscribe; the sidecar delivers batches to the route when this block is present');
        /** @var NodeBuilder $bulkChildren */
        $bulkChildren = $bulk->children();
        $maxMessagesCount = $bulkChildren->integerNode('max_messages_count');
        $maxMessagesCount->defaultNull();
        $maxMessagesCount->min(1);
        $maxAwaitDuration = $bulkChildren->integerNode('max_await_duration_ms');
        $maxAwaitDuration->defaultNull();
        $maxAwaitDuration->min(1);

        return $subscriptions;
    }

    private function bindings(): ArrayNodeDefinition
    {
        $bindings = new ArrayNodeDefinition('bindings');
        $bindings->info('Input bindings');
        /** @var NodeBuilder $children */
        $children = $bindings->arrayPrototype()->children();
        $name = $children->scalarNode('name');
        $name->isRequired();
        $name->cannotBeEmpty();
        $handler = $children->scalarNode('handler');
        $handler->isRequired();
        $handler->cannotBeEmpty();
        $handler->info('Service ID of an InputBindingHandler');
        $route = $children->scalarNode('route');
        $route->defaultNull();
        $route->info('Defaults to /{name}');

        return $bindings;
    }

    private function jobs(): ArrayNodeDefinition
    {
        $jobs = new ArrayNodeDefinition('jobs');
        $jobs->info("Job handlers; the name '*' handles every job without a handler of its own");
        /** @var NodeBuilder $children */
        $children = $jobs->arrayPrototype()->children();
        $name = $children->scalarNode('name');
        $name->isRequired();
        $name->cannotBeEmpty();
        $handler = $children->scalarNode('handler');
        $handler->isRequired();
        $handler->cannotBeEmpty();
        $handler->info('Service ID of a JobHandler');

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
