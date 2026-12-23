<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\AppCallback\AppCallbacks;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\RoutingRule;
use Dapr\PubSub\Subscription;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Subscribes the autoconfigured handler services whose class carries the {@see Subscription} attribute.
 *
 * @internal
 */
final readonly class DeclaredSubscriptionsPass implements CompilerPassInterface
{
    public const string TAG = 'dapr.topic_handler';

    #[\Override]
    public function process(ContainerBuilder $container): void
    {
        $callbacks = $container->getDefinition(AppCallbacks::class);
        $configured = self::configuredTopics($callbacks);
        $handlers = [];
        $subscriptions = [];
        foreach (array_keys($container->findTaggedServiceIds(self::TAG)) as $id) {
            $class = (string) $container
                ->getParameterBag()
                ->resolveValue($container->getDefinition($id)->getClass() ?? $id);
            foreach (Subscription::declaredBy($class) as $subscription) {
                // The app's configuration of the same topic for this handler takes the attribute's place
                if (in_array([$id, $subscription->pubsubname, $subscription->topic], $configured, true)) {
                    continue;
                }
                $definition = self::definition($subscription);
                $callbacks->addMethodCall('topic', [$definition, $id]);
                $subscriptions[] = $definition;
            }
            $handlers[$id] = new Reference($id);
        }
        if ($handlers === []) {
            return;
        }

        // @mago-expect analysis:mixed-assignment — definition arguments are untyped; checked right below
        $locator = $container->getDefinition(Psr11HandlerResolver::class)->getArgument('$container');
        if ($locator instanceof ServiceLocatorArgument) {
            $locator->setValues([...$locator->getValues(), ...$handlers]);
        }

        $configuration = $container->getDefinition(PubSubConfiguration::class);
        /** @var list<Definition> $existing */
        $existing = $configuration->getArgument('$subscriptions');
        $configuration->setArgument('$subscriptions', [...$existing, ...$subscriptions]);
    }

    /**
     * @return list<array{mixed, mixed, mixed}> handler, pub/sub component and topic of each configured subscription
     */
    private static function configuredTopics(Definition $callbacks): array
    {
        $topics = [];
        /** @var array{string, array<array-key, mixed>} $call */
        foreach ($callbacks->getMethodCalls() as $call) {
            // @mago-expect analysis:mixed-assignment — method call arguments are untyped; checked right below
            $subscription = $call[1][0] ?? null;
            if ($call[0] === 'topic' && $subscription instanceof Definition) {
                $topics[] = [
                    $call[1][1] ?? null,
                    $subscription->getArgument('$pubsubname'),
                    $subscription->getArgument('$topic'),
                ];
            }
        }

        return $topics;
    }

    /**
     * The container is dumped to PHP, so it takes definitions, not the attribute object.
     */
    private static function definition(Subscription $subscription): Definition
    {
        $bulk = $subscription->bulkSubscribe;

        return new Definition(Subscription::class, self::escaped([
            $subscription->pubsubname,
            $subscription->topic,
            $subscription->route,
            $subscription->metadata,
            $subscription->deadLetterTopic,
            $bulk === null
                ? null
                : new Definition(BulkSubscribe::class, [
                    $bulk->enabled,
                    $bulk->maxMessagesCount,
                    $bulk->maxAwaitDurationMs,
                ]),
            array_map(
                static fn(RoutingRule $rule): Definition => new Definition(RoutingRule::class, self::escaped([
                    $rule->match,
                    $rule->path,
                ])),
                $subscription->rules,
            ),
        ]));
    }

    /**
     * A `%` in an attribute is literal: percent-encoded routes are common and are no container parameters.
     *
     * @param list<mixed> $arguments
     *
     * @return list<mixed>
     */
    private static function escaped(array $arguments): array
    {
        return array_map(static fn(mixed $argument): mixed => match (true) {
            is_string($argument) => str_replace('%', '%%', $argument),
            is_array($argument) => array_map(static fn(mixed $value): mixed => is_string($value)
                ? str_replace('%', '%%', $value)
                : $value, $argument),
            default => $argument,
        }, $arguments);
    }
}
