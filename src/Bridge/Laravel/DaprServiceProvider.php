<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Actors\ObjectFactory;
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
use Dapr\Middleware\Defaults\ActorToken;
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
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;

// @mago-expect lint:too-many-methods — Service provider registers all Dapr SDK services
class DaprServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/Resources/config/dapr.php' => $this->app->configPath('dapr.php'),
        ], 'dapr-config');
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Resources/config/dapr.php', 'dapr');

        $this->registerHttpClient();
        $this->registerHandlers();
        $this->registerFacade();
        $this->registerActors();
        $this->registerPubSub();
        $this->registerRoutes();
        $this->registerState();
        $this->registerMiddleware();
        $this->registerMisc();
    }

    private function registerHttpClient(): void
    {
        $this->app->singleton(Client::class, static fn(Container $app): Client => DaprHttpClient::create([
            'base_uri' => 'http://localhost:' . $app['config']->get('dapr.http_port', '3500'),
            'allow_redirects' => false,
            'headers' => [
                'User-Agent' => 'DaprPHPSDK/v1.2',
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]));
    }

    private function registerHandlers(): void
    {
        $this->app->singleton(PromiseHandler::class);
        $this->app->singleton(StateHandler::class);
        $this->app->singleton(
            ActorHandler::class,
            static fn(Container $app): ActorHandler => new ActorHandler(
                $app->make(Client::class),
                $app->make(PromiseHandler::class),
                $app->make(ReentrancyTokenContext::class),
            ),
        );
        $this->app->singleton(PubSubHandler::class);
        $this->app->singleton(SecretsHandler::class);
        $this->app->singleton(BindingHandler::class);
        $this->app->singleton(InvokeHandler::class);
        $this->app->singleton(SidecarHandler::class);
        $this->app->singleton(WorkflowHandler::class);
        $this->app->singleton(ConfigurationHandler::class);
        $this->app->singleton(ConversationHandler::class);
        $this->app->singleton(CryptoHandler::class);
        $this->app->singleton(JobsHandler::class);
        $this->app->singleton(LockHandler::class);
        $this->app->singleton(MetadataHandler::class);
    }

    private function registerFacade(): void
    {
        $this->app->singleton(DaprClient::class);
    }

    private function registerActors(): void
    {
        $this->app->singleton(
            ActorConfig::class,
            static fn(Container $app): ActorConfig => new ActorConfig(
                actors: $app['config']->get('dapr.actors', []),
                idleTimeout: $app['config']->get('dapr.actors_config.idle_timeout'),
                scanInterval: $app['config']->get('dapr.actors_config.scan_interval'),
                drainTimeout: $app['config']->get('dapr.actors_config.drain_timeout'),
                drainEnabled: $app['config']->get('dapr.actors_config.drain_enabled'),
                reentrantConfig: $app['config']->get('dapr.actors_config.reentrant_config'),
                remindersStoragePartitions: $app['config']->get('dapr.actors_config.reminders_storage_partitions'),
                cacheClass: $app['config']->get('dapr.actors_config.cache_class', FileCache::class),
            ),
        );
        // The Laravel container autowires actors and states, so they can type-hint any bound service.
        $this->app->singleton(
            ObjectFactory::class,
            static fn(Container $app): ObjectFactory => new LaravelObjectFactory($app),
        );
        $this->app->singleton(ActorStateManager::class);
        $this->app->singleton(ActorRuntime::class);
        $this->app->singleton(ActorProxy::class);

        $this->app->bind(CacheInterface::class, static fn(Container $app): CacheInterface => $app->make($app['config']->get(
            'dapr.actors_config.cache_class',
            FileCache::class,
        )));
    }

    private function registerPubSub(): void
    {
        $this->app->singleton(
            PubSubConfiguration::class,
            static fn(Container $app): PubSubConfiguration => new PubSubConfiguration(
                default: $app['config']->get('dapr.pubsub.default', 'pubsub'),
                subscriptions: array_map(
                    static fn(array $sub): Subscription => new Subscription(
                        pubsubname: $sub['pubsub_name'],
                        topic: $sub['topic'],
                        route: $sub['route'] ?? $sub['topic'],
                    ),
                    $app['config']->get('dapr.subscriptions', []),
                ),
            ),
        );
        $this->app->singleton(
            Subscriptions::class,
            static fn(Container $app): Subscriptions => new Subscriptions($app->make(
                PubSubConfiguration::class,
            )->subscriptions),
        );
    }

    private function registerRoutes(): void
    {
        $this->app->singleton(ActorRouteHandler::class);
        $this->app->singleton(ConfigRouteHandler::class);
        $this->app->singleton(HealthRouteHandler::class);
        $this->app->singleton(SubscriptionRouteHandler::class);
    }

    private function registerState(): void
    {
        $this->app->singleton(StateManager::class);
        $this->app->bind(IManageState::class, StateManager::class);
    }

    private function registerMiddleware(): void
    {
        $this->app->singleton(ApplicationJson::class);
        $this->app->singleton(TokenAuth::class);
        $this->app->singleton(ActorToken::class);
        $this->app->singleton(Tracing::class);
        $this->app->singleton(
            HttpMiddlewareConfiguration::class,
            fn(Container $app): HttpMiddlewareConfiguration => new HttpMiddlewareConfiguration(requestMiddleware: [
                new Tracing(),
                new TokenAuth(),
                $this->app->make(ActorToken::class),
            ], responseMiddleware: [new ApplicationJson(), $this->app->make(ActorToken::class)]),
        );
    }

    private function registerMisc(): void
    {
        $this->app->singleton(HttpFactory::class);
        $this->app->singleton(ReentrancyTokenContext::class);
    }
}
