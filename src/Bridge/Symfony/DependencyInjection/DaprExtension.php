<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\DependencyInjection;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Bridge\Symfony\Cache\DaprCachePool;
use Dapr\Bridge\Symfony\DaprBundle;
use Dapr\Bridge\Symfony\Lock\DaprLockStore;
use Dapr\Bridge\Symfony\Messenger\DaprPubSubTransportFactory;
use Dapr\Client\DaprClient;
use Dapr\Client\DaprHttpClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\PubSub\Subscriptions;
use Dapr\Routes\ActorRouteHandler;
use Dapr\Routes\ConfigRouteHandler;
use Dapr\Routes\HealthRouteHandler;
use Dapr\Routes\SubscriptionRouteHandler;
use Dapr\State\IManageState;
use Dapr\State\StateManager;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

// @mago-expect lint:cyclomatic-complexity — Symfony DI extension must branch on each config section
class DaprExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $loader = new PhpFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.php');

        $container->getDefinition(Client::class)
            ->setFactory([DaprHttpClient::class, 'create'])
            ->setArgument('$config', [
                'base_uri' => 'http://localhost:' . ($config['http_port'] ?? '3500'),
                'allow_redirects' => false,
                'headers' => [
                    'User-Agent' => 'DaprPHPSDK/v1.2',
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ]);

        $container->setParameter('dapr.http_port', $config['http_port']);
        $container->setParameter('dapr.grpc_port', $config['grpc_port']);
        $container->setParameter('dapr.log_level', $config['log_level']);

        $this->configureActors($config, $container);
        $this->configurePubSub($config, $container);
        $this->configureTransports($config, $container);
    }

    private function configureActors(array $config, ContainerBuilder $container): void
    {
        $actorClasses = [];
        foreach ($config['actors'] ?? [] as $actor) {
            $actorClasses[] = $actor['class'];
        }

        $actorConfig = $config['actors_config'] ?? [];

        $container->getDefinition(ActorConfig::class)
            ->setArgument('$actors', $actorClasses)
            ->setArgument('$idleTimeout', $actorConfig['idle_timeout'] ?? null)
            ->setArgument('$scanInterval', $actorConfig['scan_interval'] ?? null)
            ->setArgument('$drainTimeout', $actorConfig['drain_timeout'] ?? null)
            ->setArgument('$drainEnabled', $actorConfig['drain_enabled'] ?? null)
            ->setArgument('$reentrantConfig', $actorConfig['reentrant_config'] ?? null)
            ->setArgument('$remindersStoragePartitions', $actorConfig['reminders_storage_partitions'] ?? null)
            ->setArgument('$cacheClass', $actorConfig['cache_class'] ?? FileCache::class);
    }

    private function configurePubSub(array $config, ContainerBuilder $container): void
    {
        $subscriptions = [];
        foreach ($config['subscriptions'] ?? [] as $sub) {
            $subscriptions[] = new Subscription(
                pubsubName: $sub['pubsub_name'],
                topic: $sub['topic'],
                route: $sub['route'],
                metadata: $sub['metadata'] ?? [],
            );
        }

        $container->getDefinition(PubSubConfiguration::class)
            ->setArgument('$default', $config['pubsub']['default'] ?? 'pubsub')
            ->setArgument('$subscriptions', $subscriptions);

        $container->getDefinition(Subscriptions::class)
            ->setFactory([self::class, 'createSubscriptions'])
            ->setArgument('$config', new Reference(PubSubConfiguration::class));
    }

    private function configureTransports(array $config, ContainerBuilder $container): void
    {
        $transports = $config['transports'] ?? [];

        if ($transports['messenger'] ?? false) {
            $container->register(DaprPubSubTransportFactory::class)
                ->setAutowired(true)
                ->setAutoconfigured(true)
                ->addTag('messenger.transport_factory');
        }

        if ($transports['lock_store'] ?? false) {
            $container->register(DaprLockStore::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
        }

        if ($transports['cache'] ?? false) {
            $container->register(DaprCachePool::class)
                ->setAutowired(true)
                ->setAutoconfigured(true);
        }
    }

    public static function createSubscriptions(PubSubConfiguration $config): Subscriptions
    {
        return new Subscriptions($config->subscriptions);
    }
}
