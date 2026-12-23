<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\AppCallback\AppCallbacks;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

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

        $children
            ->scalarNode('http_port')
            ->defaultNull()
            ->info('Dapr sidecar HTTP port on localhost; leave unset to use DAPR_HTTP_ENDPOINT, then DAPR_HTTP_PORT');
        $children->append($this->client());
        $children->append(ActorConfiguration::actors());
        $children->append(ActorConfiguration::actorProxies());
        $children->append($this->subscriptions());
        $children->append($this->bindings());
        $children->append($this->jobs());
        $children->append($this->invocations());
        $children->append($this->handlersByName('workflows', 'Workflows by name: service IDs of invokable classes'));
        $children->append($this->handlersByName(
            'activities',
            'Workflow activities by name: service IDs of invokable classes',
        ));
        $children->append($this->pubsub());
        $children->append(ActorConfiguration::actorsConfig());
        $children->append($this->transports());

        return $builder;
    }

    private function client(): ArrayNodeDefinition
    {
        $client = new ArrayNodeDefinition('client');
        $client->addDefaultsIfNotSet();
        $client->info('How the client reaches the sidecar');
        /** @var NodeBuilder $children */
        $children = $client->children();
        $children
            ->floatNode('timeout')
            ->defaultValue(60.0)
            ->min(0)
            ->info('Seconds a whole call may take; 0 for no limit');
        $children
            ->floatNode('connect_timeout')
            ->defaultValue(5.0)
            ->min(0)
            ->info('Seconds to wait for the connection to the sidecar');
        $children
            ->integerNode('retries')
            ->defaultValue(0)
            ->min(0)
            ->info('Retries of idempotent calls that got no response or a 503');
        $children
            ->booleanNode('log_calls')
            ->defaultFalse()
            ->info('Log every sidecar call at debug level through the logger service');

        return $client;
    }

    private function pubsub(): ArrayNodeDefinition
    {
        $pubsub = new ArrayNodeDefinition('pubsub');
        $pubsub->addDefaultsIfNotSet();
        $pubsub->children()->scalarNode('default')->defaultValue('pubsub');

        return $pubsub;
    }

    private function transports(): ArrayNodeDefinition
    {
        $transports = new ArrayNodeDefinition('transports');
        $transports->addDefaultsIfNotSet();
        /** @var NodeBuilder $children */
        $children = $transports->children();
        $children->booleanNode('messenger')->defaultFalse()->info('Enable Dapr PubSub Messenger transport');
        $children->booleanNode('lock_store')->defaultFalse()->info('Enable Dapr Lock store for Symfony Lock');
        $children->booleanNode('cache')->defaultFalse()->info('Enable Dapr State store as Symfony Cache pool');

        return $transports;
    }

    private function subscriptions(): ArrayNodeDefinition
    {
        $subscriptions = new ArrayNodeDefinition('subscriptions');
        $subscriptions->info(
            'Pub/sub subscriptions. Without a handler a subscription is only declared in /dapr/subscribe.',
        );
        /** @var NodeBuilder $children */
        $children = $subscriptions->arrayPrototype()->children();
        $children->scalarNode('pubsub_name')->isRequired()->cannotBeEmpty();
        $children->scalarNode('topic')->isRequired()->cannotBeEmpty();
        $children
            ->scalarNode('route')
            ->defaultNull()
            ->info('Delivery path; defaults to /dapr/pubsub/{pubsub_name}/{topic}');
        $children->scalarNode('handler')->defaultNull()->info('Service ID of a TopicHandler');
        $children->arrayNode('metadata')->useAttributeAsKey('name')->scalarPrototype();
        $children->scalarNode('dead_letter_topic')->defaultNull();
        $children->append($this->bulk());

        return $subscriptions;
    }

    private function bulk(): ArrayNodeDefinition
    {
        $bulk = new ArrayNodeDefinition('bulk');
        $bulk->canBeEnabled();
        $bulk->info('Bulk subscribe; the sidecar delivers batches to the route when this block is present');
        /** @var NodeBuilder $children */
        $children = $bulk->children();
        $children->integerNode('max_messages_count')->defaultNull()->min(1);
        $children->integerNode('max_await_duration_ms')->defaultNull()->min(1);

        return $bulk;
    }

    private function bindings(): ArrayNodeDefinition
    {
        $bindings = new ArrayNodeDefinition('bindings');
        $bindings->info('Input bindings');
        /** @var NodeBuilder $children */
        $children = $bindings->arrayPrototype()->children();
        $children->scalarNode('name')->isRequired()->cannotBeEmpty();
        $children->scalarNode('handler')->isRequired()->cannotBeEmpty()->info('Service ID of an InputBindingHandler');
        $children->scalarNode('route')->defaultNull()->info('Defaults to /{name}');

        return $bindings;
    }

    private function jobs(): ArrayNodeDefinition
    {
        $jobs = new ArrayNodeDefinition('jobs');
        $jobs->info("Job handlers; the name '*' handles every job without a handler of its own");
        /** @var NodeBuilder $children */
        $children = $jobs->arrayPrototype()->children();
        $children->scalarNode('name')->isRequired()->cannotBeEmpty();
        $children->scalarNode('handler')->isRequired()->cannotBeEmpty()->info('Service ID of a JobHandler');

        return $jobs;
    }

    private function invocations(): ArrayNodeDefinition
    {
        $invocations = new ArrayNodeDefinition('invocations');
        $invocations->info('Methods other apps call through service invocation');
        /** @var NodeBuilder $children */
        $children = $invocations->arrayPrototype()->children();
        $children
            ->scalarNode('method')
            ->isRequired()
            ->cannotBeEmpty()
            ->info('The path other apps call, such as orders/{id}');
        $children->scalarNode('handler')->isRequired()->cannotBeEmpty()->info('Service ID of an InvocationHandler');
        $children
            ->arrayNode('http_methods')
            ->requiresAtLeastOneElement()
            ->defaultValue(AppCallbacks::HTTP_METHODS)
            ->scalarPrototype()
            ->cannotBeEmpty();

        return $invocations;
    }

    private function handlersByName(string $name, string $info): ArrayNodeDefinition
    {
        $handlers = new ArrayNodeDefinition($name);
        $handlers->info($info);
        // Without this, `Send-Mail` would become `Send_Mail`
        $handlers->normalizeKeys(false);
        $handlers->useAttributeAsKey('name')->scalarPrototype()->cannotBeEmpty();

        return $handlers;
    }
}
