<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\HandlerResolver;
use Dapr\Bridge\Laravel\Console\GenerateActorProxies;
use Dapr\Bridge\Laravel\Routing\DaprRouteRegistrar;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\ConversationHandler;
use Dapr\Client\Handlers\CryptoHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\JobsHandler;
use Dapr\Client\Handlers\LockHandler;
use Dapr\Client\Handlers\MetadataHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Client\Transport\SidecarTransport;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscription;
use Dapr\State\StateManager;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Registers the Dapr services and, on boot, the routes that host the sidecar's callbacks (actors, subscriptions,
 * input bindings and jobs) through {@see DaprAppHandler}. See docs/hosting.md for the `config/dapr.php` reference.
 */
class DaprServiceProvider extends ServiceProvider
{
    /** The container key of the Guzzle client that talks to the sidecar. */
    public const string HTTP_CLIENT = 'dapr.http_client';

    /**
     * Services the container builds with no arguments of their own, so a plain self-binding is enough.
     *
     * @var list<class-string>
     */
    private const array PLAIN_SINGLETONS = [
        StateHandler::class,
        PubSubHandler::class,
        SecretsHandler::class,
        BindingHandler::class,
        InvokeHandler::class,
        SidecarHandler::class,
        WorkflowHandler::class,
        ConfigurationHandler::class,
        ConversationHandler::class,
        CryptoHandler::class,
        JobsHandler::class,
        LockHandler::class,
        MetadataHandler::class,
        \Dapr\Client\Handlers\BinaryStoreHandler::class,
        \Dapr\Client\Handlers\SearchHandler::class,
        \Dapr\Client\Handlers\VectorHandler::class,
        DaprClient::class,
        ActorStateManager::class,
        ActorRuntime::class,
        HealthCheck::class,
        StateManager::class,
        ApplicationJson::class,
        TokenAuth::class,
        ActorToken::class,
        Tracing::class,
        HttpFactory::class,
        ReentrancyTokenContext::class,
    ];

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/Resources/config/dapr.php' => $this->app->configPath('dapr.php'),
        ], 'dapr-config');

        $this->registerRoutes();

        // @mago-expect analysis:redundant-logical-operation — the provider also runs on a bare container (illuminate/* without the framework)
        if ($this->app instanceof \Illuminate\Contracts\Foundation\Application && $this->app->runningInConsole()) {
            $this->commands([GenerateActorProxies::class]);
            $this->optimizes(optimize: 'dapr:proxies');
        }
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Resources/config/dapr.php', 'dapr');

        $this->registerHttpClient();
        $this->registerSingletons();
        $this->registerActors();
        $this->registerPubSub();
        $this->registerCallbacks();
    }

    /**
     * Registers the routes while this provider boots, which is before the application's own route files load. An
     * application that cached its routes already has them in the cache.
     */
    private function registerRoutes(): void
    {
        $config = ProviderSettings::repository($this->app);
        if (!$config->get('dapr.routes.enabled', true)) {
            return;
        }

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        /** @var mixed $middleware */
        $middleware = $config->get('dapr.routes.middleware', []);
        if (
            !is_array($middleware)
            || !array_is_list($middleware)
            || !array_all($middleware, static fn(mixed $name): bool => is_string($name))
        ) {
            throw new \InvalidArgumentException('dapr.routes.middleware must be a list of middleware names');
        }

        /** @var list<string> $middleware */
        $middleware = array_values($middleware);
        new DaprRouteRegistrar(
            $this->app->make(DaprAppHandler::class),
            $middleware,
        )->register($this->app->make(Router::class));
    }

    private function registerHttpClient(): void
    {
        // The sidecar client carries the Dapr API token, so it has its own key: an app that resolves a Guzzle client for
        // other services must never receive it.
        $this->app->singleton(self::HTTP_CLIENT, HttpClientFactory::create(...));
        $this->app->singleton(SidecarTransport::class, static function (Container $app): SidecarTransport {
            $client = $app->make(self::HTTP_CLIENT);
            if (!$client instanceof \GuzzleHttp\ClientInterface) {
                throw new \UnexpectedValueException(self::HTTP_CLIENT . ' must resolve to a Guzzle client');
            }

            return new GuzzleTransport($client);
        });
    }

    private function registerSingletons(): void
    {
        foreach (self::PLAIN_SINGLETONS as $service) {
            $this->app->singleton($service);
        }

        $this->app->singleton(
            ActorHandler::class,
            static fn(Container $app): ActorHandler => new ActorHandler(
                $app->make(SidecarTransport::class),
                $app->make(ReentrancyTokenContext::class),
            ),
        );
        $this->app->singleton(
            HandlerResolver::class,
            static fn(Container $app): HandlerResolver => new Psr11HandlerResolver($app),
        );
        $this->app->singleton(HttpMiddlewareConfiguration::class, static fn(Container $app): HttpMiddlewareConfiguration => HttpMiddlewareConfiguration::defaults(
            $app->make(ActorToken::class),
            $app->make(Tracing::class),
            $app->make(TokenAuth::class),
            $app->make(ApplicationJson::class),
        ));
    }

    private function registerActors(): void
    {
        $this->app->singleton(ActorConfig::class, static function (Container $app): ActorConfig {
            $reader = new ActorSettingsReader(ProviderSettings::dapr($app));

            return new ActorConfig(
                actors: $reader->actors(),
                idleTimeout: $reader->interval('idle_timeout'),
                scanInterval: $reader->interval('scan_interval'),
                drainTimeout: $reader->interval('drain_timeout'),
                drainEnabled: ProviderSettings::nullableBool($app, 'dapr.actors_config.drain_enabled'),
                reentrantConfig: $reader->reentrantConfig(),
                remindersStoragePartitions: ProviderSettings::nullableInt(
                    $app,
                    'dapr.actors_config.reminders_storage_partitions',
                ),
                cacheClass: ProviderSettings::string($app, 'dapr.actors_config.cache_class', MemoryCache::class),
            );
        });
        // The Laravel container autowires actors and states, so they can type-hint any bound service.
        $this->app->singleton(
            ObjectFactory::class,
            static fn(Container $app): ObjectFactory => new LaravelObjectFactory($app),
        );
        $this->app->singleton(
            ActorProxy::class,
            static fn(Container $app): ActorProxy => new ActorProxy(
                $app->make(ActorHandler::class),
                $app->make(LoggerInterface::class),
                GenerateActorProxies::directory(ProviderSettings::repository($app)),
            ),
        );

        $this->app->bind(CacheInterface::class, static function (Container $app): CacheInterface {
            $cacheClass = ProviderSettings::string($app, 'dapr.actors_config.cache_class', MemoryCache::class);

            return ProviderSettings::actorCache($app->make($cacheClass));
        });
    }

    private function registerPubSub(): void
    {
        $this->app->singleton(
            PubSubConfiguration::class,
            static fn(Container $app): PubSubConfiguration => new PubSubConfiguration(
                default: ProviderSettings::string($app, 'dapr.pubsub.default', 'pubsub'),
                subscriptions: array_map(
                    static fn(array $entry): Subscription => $entry[0],
                    new CallbackSettingsReader(ProviderSettings::dapr($app))->subscriptions(),
                ),
            ),
        );
    }

    /**
     * The topics, bindings and jobs of the config, with their handlers as container identifiers: a handler is built
     * by the container when its first event arrives.
     */
    private function registerCallbacks(): void
    {
        $this->app->singleton(AppCallbacks::class, static function (Container $app): AppCallbacks {
            $reader = new CallbackSettingsReader(ProviderSettings::dapr($app));
            $callbacks = new AppCallbacks();

            foreach ($reader->subscriptions() as [$subscription, $handler]) {
                $callbacks->topic($subscription, $handler);
            }

            foreach ($reader->bindings() as $binding) {
                $callbacks->binding($binding['name'], $binding['handler'], $binding['route']);
            }

            foreach ($reader->jobs() as $job) {
                $job['name'] === '*'
                    ? $callbacks->anyJob($job['handler'])
                    : $callbacks->job($job['name'], $job['handler']);
            }

            return $callbacks;
        });
        $this->app->singleton(
            DaprAppHandler::class,
            static fn(Container $app): DaprAppHandler => new DaprAppHandler(
                $app->make(ActorRuntime::class),
                $app->make(ActorConfig::class),
                $app->make(HealthCheck::class),
                $app->make(HttpFactory::class),
                $app->make(HttpFactory::class),
                $app->make(LoggerInterface::class),
                $app->make(HttpMiddlewareConfiguration::class),
                $app->make(AppCallbacks::class),
                $app->make(HandlerResolver::class),
                reentrancyTokenContext: $app->make(ReentrancyTokenContext::class),
            ),
        );
    }
}
