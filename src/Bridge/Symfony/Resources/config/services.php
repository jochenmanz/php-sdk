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
use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Bridge\Symfony\Console\RunActors;
use Dapr\Bridge\Symfony\Console\RunTopics;
use Dapr\Bridge\Symfony\Console\RunWorkflows;
use Dapr\Bridge\Symfony\Controller\DaprCallbackController;
use Dapr\Bridge\Symfony\Routing\DaprRouteLoader;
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
use Dapr\Client\SidecarConfig;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\State\StateManager;
use Dapr\Workflow\Registry;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services->defaults()->autowire()->autoconfigure()->private();

    // HTTP client. It carries the Dapr API token, so it has its own id: an app that autowires a Guzzle client for other
    // services must never receive it.
    $services->set('dapr.http_client', Client::class);
    $services->set(\Dapr\Client\Transport\GuzzleTransport::class)->args([service('dapr.http_client')]);
    $services->alias(\Dapr\Client\Transport\SidecarTransport::class, \Dapr\Client\Transport\GuzzleTransport::class);

    // For the operations without an HTTP API; ClientDefinition sets the timeouts.
    $services->set(\Dapr\Client\Transport\GrpcTransport::class)->arg(
        '$config',
        inline_service(SidecarConfig::class)->factory([SidecarConfig::class, 'fromEnvironment']),
    );
    $services->alias(\Dapr\Client\Transport\RpcTransport::class, \Dapr\Client\Transport\GrpcTransport::class);

    $services->set(StateHandler::class);
    $services->set(ActorHandler::class)->arg('$reentrancyTokenContext', service(ReentrancyTokenContext::class));
    $services->set(PubSubHandler::class);
    $services->set(SecretsHandler::class);
    $services->set(BindingHandler::class);
    $services->set(InvokeHandler::class);
    $services->set(SidecarHandler::class);
    $services->set(WorkflowHandler::class);
    $services->set(ConfigurationHandler::class);
    $services->set(ConversationHandler::class);
    $services->set(CryptoHandler::class);
    $services->set(JobsHandler::class);
    $services->set(LockHandler::class);
    $services->set(MetadataHandler::class);
    $services->set(\Dapr\Client\Handlers\BinaryStoreHandler::class);
    $services->set(\Dapr\Client\Handlers\SearchHandler::class);
    $services->set(\Dapr\Client\Handlers\VectorHandler::class);

    $services->set(DaprClient::class);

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

    $services->set(ApplicationJson::class);
    $services->set(ActorToken::class);
    $services->set(TokenAuth::class);
    $services->set(Tracing::class);
    $services
        ->set(HttpMiddlewareConfiguration::class)
        ->factory([HttpMiddlewareConfiguration::class, 'defaults'])
        ->arg('$reentrancy', service(ActorToken::class))
        ->arg('$tracing', service(Tracing::class))
        ->arg('$tokenAuth', service(TokenAuth::class))
        ->arg('$applicationJson', service(ApplicationJson::class));

    $services->set(PubSubConfiguration::class)->factory([service(AppCallbacks::class), 'pubSubConfiguration'])->arg(
        '$default',
        'pubsub',
    );

    $services->set(AppCallbacks::class);
    $services->set(Psr11HandlerResolver::class)->arg('$container', []);
    $services->set(Registry::class)->arg('$resolver', service(Psr11HandlerResolver::class));
    if (class_exists(Command::class)) {
        $services->set(RunWorkflows::class)->tag('console.command', ['command' => 'dapr:workflows']);
        $services->set(RunActors::class)->tag('console.command', ['command' => 'dapr:actors']);
        $services->set(RunTopics::class)->tag('console.command', ['command' => 'dapr:topics']);
    }
    $services->set(HealthCheck::class);
    $services
        ->set(DaprAppHandler::class)
        ->arg('$responseFactory', service(HttpFactory::class))
        ->arg('$streamFactory', service(HttpFactory::class))
        ->arg('$handlerResolver', service(Psr11HandlerResolver::class))
        ->arg('$fallback', null)
        ->arg('$reentrancyTokenContext', service(ReentrancyTokenContext::class));

    $services->set(HttpFoundationPsr7Converter::class);
    $services->set(DaprCallbackController::class)->public()->tag('controller.service_arguments');
    $services->set(DaprRouteLoader::class)->tag('routing.loader');

    $services->set(StateManager::class);

    $services->set(HttpFactory::class);
    $services->set(ReentrancyTokenContext::class);
};
