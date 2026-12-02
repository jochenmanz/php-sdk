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
use Dapr\State\StateManager;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use LogicException;
use Psr\Log\LoggerInterface;
use TypeError;

/**
 * Registers the Dapr services and, on boot, the routes that host the sidecar's callbacks (actors, subscriptions,
 * input bindings and jobs) through {@see DaprAppHandler}. See docs/hosting.md for the `config/dapr.php` reference.
 */
// @mago-expect lint:too-many-methods — one registration method per service group
// @mago-expect lint:cyclomatic-complexity — configuration values need type checks at the Laravel boundary
class DaprServiceProvider extends ServiceProvider
{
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
        $this->registerHandlers();
        $this->registerFacade();
        $this->registerActors();
        $this->registerPubSub();
        $this->registerCallbacks();
        $this->registerState();
        $this->registerMiddleware();
        $this->registerMisc();
    }

    /**
     * Registers the routes while this provider boots, which is before the application's own route files load. An
     * application that cached its routes already has them in the cache.
     */
    private function registerRoutes(): void
    {
        $config = self::config($this->app);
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
            throw new InvalidArgumentException('dapr.routes.middleware must be a list of middleware names');
        }

        /** @var list<string> $middleware */
        $middleware = array_values($middleware);
        new DaprRouteRegistrar(
            $this->app->make(DaprAppHandler::class),
            $middleware,
        )->register($this->app->make(Router::class));
    }

    /**
     * The `dapr` block of the config, which the settings readers validate.
     *
     * @return array<array-key, mixed>
     */
    private static function settings(Container $app): array
    {
        /** @var mixed $settings */
        $settings = self::config($app)->get('dapr', []);

        return is_array($settings) ? $settings : [];
    }

    private static function config(Container $app): ConfigRepository
    {
        $config = $app->make('config');

        return $config instanceof ConfigRepository
            ? $config
            : throw new LogicException(
                'The Dapr provider needs the `config` service to be an Illuminate config repository',
            );
    }

    private static function nullableBoolConfig(Container $app, string $key): ?bool
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::config($app)->get($key);
        if ($value === null || is_bool($value)) {
            return $value;
        }

        throw new TypeError("Config value '{$key}' must be a boolean or null");
    }

    private static function nullableIntConfig(Container $app, string $key): ?int
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::config($app)->get($key);
        if ($value === null || is_int($value)) {
            return $value;
        }

        throw new TypeError("Config value '{$key}' must be an integer or null");
    }

    private static function stringConfig(Container $app, string $key, string $default): string
    {
        // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; the value is checked below.
        $value = self::config($app)->get($key, $default);
        if (is_string($value)) {
            return $value;
        }

        throw new TypeError("Config value '{$key}' must be a string");
    }

    private function registerHttpClient(): void
    {
        $this->app->singleton(Client::class, static function (Container $app): Client {
            $config = self::config($app);
            // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
            $timeout = $config->get('dapr.client.timeout', DaprHttpClient::DEFAULT_TIMEOUT);
            // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
            $connect = $config->get('dapr.client.connect_timeout', DaprHttpClient::DEFAULT_CONNECT_TIMEOUT);
            // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
            $retries = $config->get('dapr.client.retries', 0);

            // @mago-expect analysis:mixed-assignment — Laravel config values are untyped; checked below
            $port = $config->get('dapr.http_port');
            $options = [
                'timeout' => is_numeric($timeout) ? (float) $timeout : null,
                'connectTimeout' => is_numeric($connect) ? (float) $connect : DaprHttpClient::DEFAULT_CONNECT_TIMEOUT,
                'logger' => $config->get('dapr.client.log_calls', false) === true
                    ? $app->make(LoggerInterface::class)
                    : null,
                'retries' => is_int($retries) ? $retries : 0,
            ];

            // An explicit port is the app's own choice; otherwise the sidecar is found as every Dapr SDK does.
            return is_string($port) && $port !== '' || is_int($port)
                ? DaprHttpClient::sidecar($port, ...$options)
                : DaprHttpClient::fromEnvironment(...$options);
        });
        $this->app->alias(Client::class, \GuzzleHttp\ClientInterface::class);
        $this->app->singleton(
            \Dapr\Client\Transport\SidecarTransport::class,
            static fn(Container $app): \Dapr\Client\Transport\SidecarTransport => new \Dapr\Client\Transport\GuzzleTransport($app->make(Client::class)),
        );
    }

    private function registerHandlers(): void
    {
        $this->app->singleton(StateHandler::class);
        $this->app->singleton(
            ActorHandler::class,
            static fn(Container $app): ActorHandler => new ActorHandler(
                $app->make(\Dapr\Client\Transport\SidecarTransport::class),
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
        $this->app->singleton(\Dapr\Client\Handlers\BinaryStoreHandler::class);
        $this->app->singleton(\Dapr\Client\Handlers\SearchHandler::class);
        $this->app->singleton(\Dapr\Client\Handlers\VectorHandler::class);
    }

    private function registerFacade(): void
    {
        $this->app->singleton(DaprClient::class);
    }

    private function registerActors(): void
    {
        $this->app->singleton(ActorConfig::class, static function (Container $app): ActorConfig {
            $reader = new ActorSettingsReader(self::settings($app));

            return new ActorConfig(
                actors: $reader->actors(),
                idleTimeout: $reader->interval('idle_timeout'),
                scanInterval: $reader->interval('scan_interval'),
                drainTimeout: $reader->interval('drain_timeout'),
                drainEnabled: self::nullableBoolConfig($app, 'dapr.actors_config.drain_enabled'),
                reentrantConfig: $reader->reentrantConfig(),
                remindersStoragePartitions: self::nullableIntConfig(
                    $app,
                    'dapr.actors_config.reminders_storage_partitions',
                ),
                cacheClass: self::stringConfig($app, 'dapr.actors_config.cache_class', MemoryCache::class),
            );
        });
        // The Laravel container autowires actors and states, so they can type-hint any bound service.
        $this->app->singleton(
            ObjectFactory::class,
            static fn(Container $app): ObjectFactory => new LaravelObjectFactory($app),
        );
        $this->app->singleton(ActorStateManager::class);
        $this->app->singleton(ActorRuntime::class);
        $this->app->singleton(
            ActorProxy::class,
            static fn(Container $app): ActorProxy => new ActorProxy(
                $app->make(ActorHandler::class),
                $app->make(LoggerInterface::class),
                GenerateActorProxies::directory(self::config($app)),
            ),
        );

        $this->app->bind(CacheInterface::class, static function (Container $app): CacheInterface {
            $cacheClass = self::stringConfig($app, 'dapr.actors_config.cache_class', MemoryCache::class);

            return self::actorCache($app->make($cacheClass));
        });
    }

    private static function actorCache(mixed $cache): CacheInterface
    {
        return $cache instanceof CacheInterface
            ? $cache
            : throw new TypeError('The configured actor cache must implement CacheInterface');
    }

    private function registerPubSub(): void
    {
        $this->app->singleton(
            PubSubConfiguration::class,
            static fn(Container $app): PubSubConfiguration => new PubSubConfiguration(
                default: self::stringConfig($app, 'dapr.pubsub.default', 'pubsub'),
                subscriptions: array_map(
                    static fn(array $entry): Subscription => $entry[0],
                    new CallbackSettingsReader(self::settings($app))->subscriptions(),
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
            $reader = new CallbackSettingsReader(self::settings($app));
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
            HandlerResolver::class,
            static fn(Container $app): HandlerResolver => new Psr11HandlerResolver($app),
        );
        $this->app->singleton(HealthCheck::class);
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

    private function registerState(): void
    {
        $this->app->singleton(StateManager::class);
    }

    private function registerMiddleware(): void
    {
        $this->app->singleton(ApplicationJson::class);
        $this->app->singleton(TokenAuth::class);
        $this->app->singleton(ActorToken::class);
        $this->app->singleton(Tracing::class);
        $this->app->singleton(HttpMiddlewareConfiguration::class, static fn(Container $app): HttpMiddlewareConfiguration => HttpMiddlewareConfiguration::defaults(
            $app->make(ActorToken::class),
            $app->make(Tracing::class),
            $app->make(TokenAuth::class),
            $app->make(ApplicationJson::class),
        ));
    }

    private function registerMisc(): void
    {
        $this->app->singleton(HttpFactory::class);
        $this->app->singleton(ReentrancyTokenContext::class);
    }
}
