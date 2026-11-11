<?php

declare(strict_types=1);

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\HealthCheck;
use Dapr\Actors\Internal\Caches\CacheInterface;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Actors\ObjectFactory;
use Dapr\AppCallback\AppCallbacks;
use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Bridge\Psr11\Psr11HandlerResolver;
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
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
use Dapr\State\IManageState;
use Dapr\State\StateManager;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services();

    $services->defaults()->autowire()->autoconfigure()->private();

    // HTTP client
    $services->set(Client::class);

    // Handlers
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
    $services->set(PromiseHandler::class);

    // Facade
    $services->set(DaprClient::class);

    // Actors
    $services
        ->set(ActorConfig::class)
        ->arg('$actors', [])
        ->arg('$idleTimeout', null)
        ->arg('$scanInterval', null)
        ->arg('$drainTimeout', null)
        ->arg('$drainEnabled', null)
        ->arg('$reentrantConfig', null)
        ->arg('$remindersStoragePartitions', null)
        ->arg('$cacheClass', FileCache::class);

    // DaprExtension gives the factory a service locator holding the dependencies of the configured actors
    $services->alias(ObjectFactory::class, Psr11ObjectFactory::class);
    $services->set(Psr11ObjectFactory::class);
    $services->set(ActorStateManager::class);
    $services->set(ActorRuntime::class);
    $services->set(ActorProxy::class);

    // Cache
    $services->alias(CacheInterface::class, FileCache::class);
    $services->set(FileCache::class);

    // Middleware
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

    // Pub/Sub
    $services->set(PubSubConfiguration::class)->arg('$default', 'pubsub')->arg('$subscriptions', []);

    // App callbacks. DaprExtension fills AppCallbacks with the configured topics, bindings and jobs, and gives the
    // resolver a locator of their handler services.
    $services->set(AppCallbacks::class);
    $services->set(Psr11HandlerResolver::class)->arg('$container', []);
    $services->set(HealthCheck::class);
    $services
        ->set(DaprAppHandler::class)
        ->arg('$responseFactory', service(HttpFactory::class))
        ->arg('$streamFactory', service(HttpFactory::class))
        ->arg('$handlerResolver', service(Psr11HandlerResolver::class))
        ->arg('$fallback', null)
        ->arg('$reentrancyTokenContext', service(ReentrancyTokenContext::class));

    // Routing: `$routes->import('.', 'dapr')` in the application's route configuration
    $services->set(HttpFoundationPsr7Converter::class);
    $services->set(DaprCallbackController::class)->public()->tag('controller.service_arguments');
    $services->set(DaprRouteLoader::class)->tag('routing.loader');

    // State
    $services->alias(IManageState::class, StateManager::class);
    $services->set(StateManager::class);

    // Other
    $services->set(HttpFactory::class);
    $services->set(ReentrancyTokenContext::class);
};
