<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel;

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\AppCallback\Internal\HandlerResolver;
use Dapr\Bridge\Internal\CallbackSettings;
use Dapr\Bridge\Internal\ClientHandlers;
use Dapr\Bridge\Laravel\Internal\ActorSettingsReader;
use Dapr\Bridge\Laravel\Internal\CachedEnvironment;
use Dapr\Bridge\Laravel\Internal\Console\GenerateActorProxies;
use Dapr\Bridge\Laravel\Internal\Console\RunActors;
use Dapr\Bridge\Laravel\Internal\Console\RunTopics;
use Dapr\Bridge\Laravel\Internal\Console\RunWorkflows;
use Dapr\Bridge\Laravel\Internal\DaprRouteRegistrar;
use Dapr\Bridge\Laravel\Internal\LaravelObjectFactory;
use Dapr\Bridge\Laravel\Internal\ProviderSettings;
use Dapr\Bridge\Laravel\Internal\ReportingLogger;
use Dapr\Bridge\Laravel\Internal\TransportFactory;
use Dapr\Bridge\Psr11\Internal\Psr11HandlerResolver;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Internal\Transport\RpcTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\State\StateManager;
use Dapr\Workflow\Registry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class DaprServiceProvider extends ServiceProvider
{
    /**
     * Services the container builds with no arguments of their own, so a plain self-binding is enough.
     *
     * @var list<class-string>
     */
    private const array PLAIN_SINGLETONS = [
        ActorRuntime::class,
        HealthCheck::class,
        StateManager::class,
    ];

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/Resources/config/dapr.php' => $this->app->configPath('dapr.php'),
        ], 'dapr-config');

        $this->registerRoutes();

        // @mago-expect analysis:redundant-logical-operation — the provider also runs on a bare container (illuminate/* without the framework)
        if ($this->app instanceof \Illuminate\Contracts\Foundation\Application && $this->app->runningInConsole()) {
            $this->commands([GenerateActorProxies::class, RunActors::class, RunTopics::class, RunWorkflows::class]);
            $this->optimizes(optimize: 'dapr:proxies');
        }
    }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Resources/config/dapr.php', 'dapr');
        CachedEnvironment::apply(
            ProviderSettings::repository($this->app),
            $this->app instanceof CachesConfiguration && $this->app->configurationIsCached(),
        );

        $this->registerTransports();
        $this->registerSingletons();
        $this->registerActors();
        $this->registerCallbacks();
    }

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

    private function registerTransports(): void
    {
        $this->app->singleton(SidecarTransport::class, TransportFactory::http(...));
        $this->app->singleton(RpcTransport::class, TransportFactory::rpc(...));
    }

    private function registerSingletons(): void
    {
        $this->app->bind(
            ReportingLogger::class,
            static fn(Container $app): ReportingLogger => new ReportingLogger(
                $app->make(LoggerInterface::class),
                $app->bound(ExceptionHandler::class)
                    ? static fn(): ExceptionHandler => $app->make(ExceptionHandler::class)
                    : null,
            ),
        );
        $this->app->when(ActorRuntime::class)->needs(LoggerInterface::class)->give(ReportingLogger::class);
        foreach (self::PLAIN_SINGLETONS as $service) {
            $this->app->singleton($service);
        }

        $this->followReplacedClient();
        $this->app->singleton(DaprClient::class, static fn(Container $app): DaprClient => DaprClient::over(
            $app->make(SidecarTransport::class),
            $app->make(RpcTransport::class),
            static fn(): LoggerInterface => $app->make(LoggerInterface::class),
        ));
        foreach (ClientHandlers::classes() as $handler) {
            $this->app->singleton($handler, static fn(Container $app): object => $app->make(DaprClient::class)->handler(
                $handler,
            ));
        }
        $this->app->singleton(
            HandlerResolver::class,
            static fn(Container $app): HandlerResolver => new Psr11HandlerResolver($app),
        );
    }

    /**
     * A test may put the client of a FakeSidecar in the place of this one after the app has created what uses it. Must run
     * before the client is bound: Laravel would create it otherwise.
     */
    private function followReplacedClient(): void
    {
        $app = $this->app;
        if (!$app instanceof \Illuminate\Container\Container) {
            return;
        }
        $users = [StateManager::class, ActorRuntime::class, ActorProxy::class, DaprAppHandler::class];
        $app->rebinding(DaprClient::class, static function () use ($app, $users): void {
            foreach ([...ClientHandlers::classes(), ...$users] as $service) {
                $app->forgetInstance($service);
            }
        });
    }

    private function registerActors(): void
    {
        $this->app->singleton(ActorConfig::class, static function (Container $app): ActorConfig {
            $reader = new ActorSettingsReader(ProviderSettings::dapr($app));

            return new ActorConfig(
                // @mago-expect analysis:possibly-invalid-argument — ActorConfig checks that the classes are actors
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
                keepActive: ProviderSettings::nullableBool($app, 'dapr.actors_config.keep_active') ?? false,
            );
        });
        // The Laravel container autowires actors, so they can type-hint any bound service.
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
    }

    private function registerCallbacks(): void
    {
        $this->app->singleton(Registry::class, static fn(Container $app): Registry => new CallbackSettings(ProviderSettings::dapr(
            $app,
        ))->workflows($app->make(HandlerResolver::class)));
        $this->app->singleton(AppCallbacks::class, static fn(Container $app): AppCallbacks => new CallbackSettings(ProviderSettings::dapr(
            $app,
        ))->callbacks($app->make(Registry::class)));
        $this->app->singleton(
            DaprAppHandler::class,
            static fn(Container $app): DaprAppHandler => new DaprAppHandler(
                $app->make(ActorRuntime::class),
                $app->make(ActorConfig::class),
                $app->make(HealthCheck::class),
                $app->make(ReportingLogger::class),
                $app->make(AppCallbacks::class),
                $app->make(HandlerResolver::class),
                $app->make(DaprClient::class),
            ),
        );
    }
}
