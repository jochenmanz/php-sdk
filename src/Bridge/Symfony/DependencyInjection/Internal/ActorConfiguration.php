<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection\Internal;

use DateInterval;
use Exception;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\ScalarNodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

/**
 * @internal
 */
final class ActorConfiguration
{
    public static function actors(): ArrayNodeDefinition
    {
        $actors = new ArrayNodeDefinition('actors');
        $actors->info('Actor classes');

        $actor = $actors->arrayPrototype();
        /** @var NodeBuilder $actorChildren */
        $actorChildren = $actor->children();
        $actorChildren
            ->scalarNode('class')
            ->isRequired()
            ->cannotBeEmpty()
            ->validate()
            ->ifTrue(
                static fn(mixed $class): bool => (
                    !is_string($class) || !(class_exists($class) || interface_exists($class))
                ),
            )
            ->thenInvalid('Actor class %s does not exist.');
        $actorChildren
            ->scalarNode('type')
            ->defaultNull()
            ->info('Dapr actor type; defaults to the short name of the class');
        $actor->validate()->always(self::defaultActorType(...));
        $actors->validate()->always(self::rejectDuplicateActorTypes(...));

        return $actors;
    }

    public static function actorProxies(): ArrayNodeDefinition
    {
        $proxies = new ArrayNodeDefinition('actor_proxies');
        $proxies->info('Actor interfaces called through ActorProxy; cache:warmup generates their proxy classes');
        $proxies
            ->scalarPrototype()
            ->validate()
            ->ifTrue(static fn(mixed $interface): bool => !is_string($interface) || !interface_exists($interface))
            ->thenInvalid('Actor proxy interface %s does not exist.');

        return $proxies;
    }

    public static function actorsConfig(): ArrayNodeDefinition
    {
        $actorsConfig = new ArrayNodeDefinition('actors_config');
        $actorsConfig->addDefaultsIfNotSet();
        /** @var NodeBuilder $children */
        $children = $actorsConfig->children();
        $children->append(self::duration('idle_timeout'));
        $children->append(self::duration('scan_interval'));
        $children->append(self::duration('drain_timeout'));
        $children->booleanNode('drain_enabled')->defaultNull();
        $children->integerNode('reminders_storage_partitions')->defaultNull()->min(1);
        $children
            ->scalarNode('cache_class')
            ->defaultValue('Dapr\Actors\Cache\MemoryCache')
            ->validate()
            ->ifTrue(static fn(mixed $class): bool => !is_string($class) || !class_exists($class))
            ->thenInvalid('Cache class %s does not exist.');
        $children
            ->booleanNode('keep_active')
            ->defaultFalse()
            ->info('Keep actors in memory between turns; only when a single long-running process serves the app');
        $children->append(self::reentrancy());

        return $actorsConfig;
    }

    public static function reentrancy(): ArrayNodeDefinition
    {
        $reentrancy = new ArrayNodeDefinition('reentrancy');
        $reentrancy->addDefaultsIfNotSet();
        $reentrancy->info('Actor reentrancy, as the sidecar reads it from /dapr/config');
        /** @var NodeBuilder $children */
        $children = $reentrancy->children();
        $children->booleanNode('enabled')->defaultFalse();
        $children->integerNode('max_stack_depth')->defaultNull()->min(1);

        return $reentrancy;
    }

    /**
     * @param array<array-key, mixed> $configured
     * @return array<array-key, mixed>
     */
    private static function defaultActorType(array $configured): array
    {
        $configured['type'] ??= basename(str_replace('\\', '/', (string) $configured['class']));

        return $configured;
    }

    /**
     * @param array<array-key, mixed> $configured
     * @return array<array-key, mixed>
     */
    private static function rejectDuplicateActorTypes(array $configured): array
    {
        /** @var list<array{class: string, type: string}> $configured */
        $types = array_count_values(array_column($configured, 'type'));
        $duplicate = array_find_key($types, static fn(int $count): bool => $count > 1);

        return $duplicate === null
            ? $configured
            : throw new InvalidConfigurationException(
                "Actor type \"{$duplicate}\" is configured for more than one class.",
            );
    }

    private static function duration(string $name): ScalarNodeDefinition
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
