<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ReentrantConfig;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\Bridge\Internal\ActorSettings;
use Dapr\Bridge\Internal\CallbackSettings;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Bridge\Symfony\DependencyInjection\Internal\ActorDependencyReferences;
use Dapr\Bridge\Symfony\DependencyInjection\Internal\ClientDefinition;
use Dapr\Bridge\Symfony\DependencyInjection\Internal\DeclaredSubscriptionsPass;
use Dapr\Bridge\Symfony\Internal\ActorProxyCacheWarmer;
use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransportFactory;
use Dapr\Client\Transport\CurlTransport;
use Dapr\Client\Transport\GrpcTransport;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use DateInterval;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @phpstan-type SubscriptionConfig array{
 *     pubsub_name: string,
 *     topic: string,
 *     route: string|null,
 *     handler: string|null,
 *     metadata: array<string, bool|int|string>,
 *     dead_letter_topic: string|null,
 *     bulk: array{enabled: bool, max_messages_count: int|null, max_await_duration_ms: int|null},
 * }
 * @phpstan-type DaprConfig array{
 *     http_port: string|int|null,
 *     client: array{timeout: float, connect_timeout: float, retries: int, log_calls: bool},
 *     actors: list<array{class: class-string, type: string}>,
 *     actor_proxies: list<class-string>,
 *     actors_config: array{
 *         idle_timeout: int|string|null,
 *         scan_interval: int|string|null,
 *         drain_timeout: int|string|null,
 *         drain_enabled: bool|null,
 *         reminders_storage_partitions: int|null,
 *         cache_class: class-string,
 *         keep_active: bool,
 *         reentrancy: array{enabled: bool, max_stack_depth: int|null},
 *     },
 *     subscriptions: list<SubscriptionConfig>,
 *     bindings: list<array{name: string, handler: string, route: string|null}>,
 *     jobs: list<array{name: string, handler: string}>,
 *     workflows: array<string, non-empty-array<array-key, string>>,
 *     activities: array<string, string>,
 *     invocations: list<array{method: string, handler: string, http_methods: non-empty-list<string>}>,
 *     transports: array{messenger: bool, lock_store: bool, cache: bool},
 * }
 */
final class DaprExtension extends Extension
{
    #[\Override]
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        /** @var DaprConfig $config */
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');

        ClientDefinition::configure(
            $container->getDefinition(CurlTransport::class),
            $config['http_port'],
            $config['client'],
        );
        ClientDefinition::configureTimeouts($container->getDefinition(GrpcTransport::class), $config['client']);

        $container->setParameter('dapr.http_port', $config['http_port']);

        $this->configureActors($config, $container);
        $this->configureCallbacks($config, $container);
        $this->configureTransports($config, $container);
    }

    /**
     * @param DaprConfig $config
     */
    private function configureActors(array $config, ContainerBuilder $container): void
    {
        $actorClasses = array_column($config['actors'], 'class', 'type');
        $actorConfig = $config['actors_config'];

        $container
            ->getDefinition(ActorConfig::class)
            ->setArgument('$actors', $actorClasses)
            ->setArgument('$idleTimeout', $this->interval($actorConfig['idle_timeout']))
            ->setArgument('$scanInterval', $this->interval($actorConfig['scan_interval']))
            ->setArgument('$drainTimeout', $this->interval($actorConfig['drain_timeout']))
            ->setArgument('$drainEnabled', $actorConfig['drain_enabled'])
            ->setArgument('$reentrantConfig', $this->reentrantConfig($actorConfig['reentrancy']))
            ->setArgument('$remindersStoragePartitions', $actorConfig['reminders_storage_partitions'])
            ->setArgument('$cacheClass', $actorConfig['cache_class'])
            ->setArgument('$keepActive', $actorConfig['keep_active']);

        // A Symfony service cannot take the runtime arguments of an actor, so the factory builds actors, states
        // and caches itself and takes only their typed dependencies from this locator. The locator also reaches
        // private services.
        $dependencies = ActorDependencyReferences::forClasses([
            ...array_values($actorClasses),
            $actorConfig['cache_class'],
        ]);
        $container->getDefinition(Psr11ObjectFactory::class)->setArgument('$container', ServiceLocatorTagPass::register(
            $container,
            $dependencies,
        ));

        // Generated proxy classes are PHP files in the kernel cache, so cache:clear drops them and opcache keeps them
        $proxyCacheDir = '%kernel.cache_dir%/dapr/proxies';
        $container->getDefinition(ActorProxy::class)->setArgument('$proxyCacheDir', $proxyCacheDir);
        $container
            ->register(ActorProxyCacheWarmer::class, ActorProxyCacheWarmer::class)
            ->setArgument('$interfaces', $config['actor_proxies'])
            ->setArgument('$proxyCacheDir', $proxyCacheDir)
            ->setArgument('$logger', new Reference(LoggerInterface::class))
            ->addTag('kernel.cache_warmer');
    }

    /**
     * Registers the callbacks when the container creates them. Handlers are service IDs that a locator resolves when
     * the first event arrives, which keeps them private and lazy.
     *
     * @param DaprConfig $config
     */
    private function configureCallbacks(array $config, ContainerBuilder $container): void
    {
        $settings = new Definition(CallbackSettings::class, [[
            // An app may have given its entries keys
            'subscriptions' => array_values($config['subscriptions']),
            'bindings' => array_values($config['bindings']),
            'jobs' => array_values($config['jobs']),
            'invocations' => array_values($config['invocations']),
            'workflows' => $config['workflows'],
            'activities' => $config['activities'],
        ]]);
        $container->getDefinition(AppCallbacks::class)->setFactory([$settings, 'callbacks']);
        $container->getDefinition(Registry::class)->setFactory([$settings, 'workflows']);

        $handlers = [
            ...array_column($config['subscriptions'], 'handler'),
            ...array_column($config['bindings'], 'handler'),
            ...array_column($config['jobs'], 'handler'),
            ...array_column($config['invocations'], 'handler'),
            ...array_merge(...array_map(array_values(...), array_values($config['workflows']))),
            ...array_values($config['activities']),
        ];
        $references = [];
        foreach (array_filter(array_unique($handlers)) as $id) {
            $references[$id] = new Reference($id);
        }
        $container->getDefinition(Psr11HandlerResolver::class)->setArgument(
            '$container',
            new ServiceLocatorArgument($references),
        );

        // `#[Subscription]` on a handler service: DeclaredSubscriptionsPass adds it to the ones configured above
        $container->registerAttributeForAutoconfiguration(Subscription::class, static function (ChildDefinition $definition): void {
            $definition->addTag(DeclaredSubscriptionsPass::TAG);
        });
    }

    /**
     * @param int|string|null $duration already validated
     */
    private function interval(int|string|null $duration): ?Definition
    {
        if ($duration === null) {
            return null;
        }

        return new Definition(DateInterval::class, [$duration])->setFactory([ActorSettings::class, 'duration']);
    }

    /**
     * @param array{enabled: bool, max_stack_depth: int|null} $reentrancy
     */
    private function reentrantConfig(array $reentrancy): ?Definition
    {
        return (
            $reentrancy['enabled']
                ? new Definition(ReentrantConfig::class, ['$maxStackDepth' => $reentrancy['max_stack_depth']])
                : null
        );
    }

    /**
     * @param DaprConfig $config
     */
    private function configureTransports(array $config, ContainerBuilder $container): void
    {
        $transports = $config['transports'];

        if ($transports['messenger']) {
            $container
                ->register(DaprPubSubTransportFactory::class)
                ->setAutowired(true)
                ->setAutoconfigured(true)
                ->addTag('messenger.transport_factory');
        }

        if ($transports['lock_store']) {
            $container->register(DaprLockStore::class)->setAutowired(true)->setAutoconfigured(true);
        }

        if ($transports['cache']) {
            $container->register(DaprCachePool::class)->setAutowired(true)->setAutoconfigured(true);
        }
    }
}
