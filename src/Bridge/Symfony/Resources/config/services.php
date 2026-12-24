<?php

declare(strict_types=1);

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\Cache\CacheInterface;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\ActorStateManager;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\AppCallback\Internal\AppCallbacks;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Bridge\Symfony\Internal\Console\RunActors;
use Dapr\Bridge\Symfony\Internal\Console\RunTopics;
use Dapr\Bridge\Symfony\Internal\Console\RunWorkflows;
use Dapr\Bridge\Symfony\Internal\DaprCallbackController;
use Dapr\Bridge\Symfony\Internal\DaprRouteLoader;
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
use Dapr\Client\SidecarConfig;
use Dapr\State\StateManager;
use Dapr\Workflow\Registry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_locator;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services->defaults()->autowire()->autoconfigure()->private();

    // ClientDefinition sets the sidecar, the timeouts, the retries and the logger.
    $services->set(\Dapr\Client\Internal\Transport\CurlTransport::class);
    $services->alias(
        \Dapr\Client\Internal\Transport\SidecarTransport::class,
        \Dapr\Client\Internal\Transport\CurlTransport::class,
    );

    // For the operations without an HTTP API; ClientDefinition sets the timeouts.
    $services->set(\Dapr\Client\Internal\Transport\GrpcTransport::class)->arg(
        '$config',
        inline_service(SidecarConfig::class)->factory([SidecarConfig::class, 'fromEnvironment']),
    );
    $services->alias(
        \Dapr\Client\Internal\Transport\RpcTransport::class,
        \Dapr\Client\Internal\Transport\GrpcTransport::class,
    );

    $handlers = [
        StateHandler::class,
        ActorHandler::class,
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
    ];
    // An application may replace the client, for example with the one of a FakeSidecar: its handlers follow.
    foreach ($handlers as $handler) {
        $services
            ->set($handler)
            ->autowire(false)
            ->factory([service(DaprClient::class), 'handler'])
            ->args([$handler]);
    }
    $services
        ->set(DaprClient::class)
        ->factory([DaprClient::class, 'over'])
        ->autowire(false)
        ->args([
            service(\Dapr\Client\Internal\Transport\SidecarTransport::class),
            service(\Dapr\Client\Internal\Transport\RpcTransport::class),
            service('logger')->nullOnInvalid(),
        ]);

    $services
        ->set(ActorConfig::class)
        ->arg('$actors', [])
        ->arg('$idleTimeout', null)
        ->arg('$scanInterval', null)
        ->arg('$drainTimeout', null)
        ->arg('$drainEnabled', null)
        ->arg('$reentrantConfig', null)
        ->arg('$remindersStoragePartitions', null)
        ->arg('$cacheClass', MemoryCache::class);

    $services->alias(ObjectFactory::class, Psr11ObjectFactory::class);
    $services->set(Psr11ObjectFactory::class);
    $services->set(ActorStateManager::class);
    $services->set(ActorRuntime::class);
    $services->set(ActorProxy::class);

    $services->alias(CacheInterface::class, MemoryCache::class);
    $services->set(MemoryCache::class);

    $services->set(AppCallbacks::class);
    $services->set(Psr11HandlerResolver::class)->arg('$container', []);
    $services->set(Registry::class)->arg('$resolver', service(Psr11HandlerResolver::class));
    if (class_exists(Command::class)) {
        $services->set(RunWorkflows::class)->tag('console.command', ['command' => 'dapr:workflows']);
        $services->set(RunActors::class)->tag('console.command', ['command' => 'dapr:actors']);
        $services->set(RunTopics::class)->tag('console.command', ['command' => 'dapr:topics']);
    }
    $services->set(HealthCheck::class);
    $services->set(DaprAppHandler::class)->arg('$handlerResolver', service(Psr11HandlerResolver::class))->arg(
        '$fallback',
        null,
    );

    $services->set(HttpFoundationPsr7Converter::class);
    $services->set(DaprCallbackController::class)->public()->tag('controller.service_arguments');
    $services->set(DaprRouteLoader::class)->tag('routing.loader');

    $services->set(StateManager::class);
};
