<?php

declare(strict_types=1);

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorRuntimeConfiguration;
use Dapr\Actors\Generators\ProxyFactory;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\App;
use Dapr\AppConfiguration;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Handlers\BindingHandler;
use Dapr\Client\Handlers\InvokeHandler;
use Dapr\Client\Handlers\PromiseHandler;
use Dapr\Client\Handlers\PubSubHandler;
use Dapr\Client\Handlers\SecretsHandler;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Handlers\WorkflowHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Deserialization\DeserializationConfig;
use Dapr\Deserialization\Deserializer;
use Dapr\Deserialization\IDeserializer;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscriptions;
use Dapr\Routes\ActorRouteHandler;
use Dapr\Routes\ConfigRouteHandler;
use Dapr\Routes\HealthRouteHandler;
use Dapr\Routes\SubscriptionRouteHandler;
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\SerializationConfig;
use Dapr\Serialization\Serializer;
use Dapr\State\IManageState;
use Dapr\State\Internal\Transaction;
use Dapr\State\StateManager;
use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use function DI\autowire;
use function DI\create;
use function DI\env;
use function DI\get;

return [
    // logging
    'dapr.log.level' => LogLevel::WARNING,
    'dapr.log.handler' => [
        create(ErrorLogHandler::class)->constructor(level: get('dapr.log.level')),
    ],
    'dapr.log.processor' => [create(PsrLogMessageProcessor::class)],
    'dapr.logger' => create(Logger::class)->constructor('DAPR', get('dapr.log.handler'), get('dapr.log.processor')),
    // default logger to prevent breaking existing code
    LoggerInterface::class => create(Logger::class)->constructor(
        'APP',
        get('dapr.log.handler'),
        get('dapr.log.processor'),
    ),
    // internal functionality
    'dapr.internal.serializer' => autowire(Serializer::class)->constructorParameter('logger', get('dapr.logger')),
    'dapr.internal.deserializer' => autowire(Deserializer::class)->constructorParameter('logger', get('dapr.logger')),
    // HTTP client
    Client::class => fn(ContainerInterface $container): Client => new Client([
        'base_uri' => 'http://localhost:' . $container->get('dapr.port'),
        'allow_redirects' => false,
        'headers' => [
            'User-Agent' => 'DaprPHPSDK/v1.2',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ],
    ]),
    PromiseHandler::class => create(),
    // handlers
    StateHandler::class => autowire(),
    ActorHandler::class => autowire(),
    PubSubHandler::class => autowire(),
    SecretsHandler::class => autowire(),
    BindingHandler::class => autowire(),
    InvokeHandler::class => autowire(),
    SidecarHandler::class => autowire(),
    WorkflowHandler::class => autowire(),
    // typed configuration value objects
    AppConfiguration::class => create(AppConfiguration::class)->constructor(
        port: get('dapr.port'),
        logLevel: get('dapr.log.level'),
    ),
    HttpMiddlewareConfiguration::class => create(HttpMiddlewareConfiguration::class)->constructor(
        requestMiddleware: get('dapr.http.middleware.request'),
        responseMiddleware: get('dapr.http.middleware.response'),
    ),
    PubSubConfiguration::class => create(PubSubConfiguration::class)->constructor(
        default: get('dapr.pubsub.default'),
        subscriptions: get('dapr.subscriptions'),
    ),
    // SDK wiring
    ActorRuntimeConfiguration::class => create(ActorRuntimeConfiguration::class)->constructor(
        actors: get('dapr.actors'),
        idleTimeout: get('dapr.actors.idle_timeout'),
        scanInterval: get('dapr.actors.scan_interval'),
        drainTimeout: get('dapr.actors.drain_timeout'),
        drainEnabled: get('dapr.actors.drain_enabled'),
        reentrantConfig: get('dapr.actors.reentrant_config'),
        remindersStoragePartitions: get('dapr.actors.reminders_storage_partitions'),
        cacheClass: get('dapr.actors.cache'),
    ),
    ActorConfig::class =>
        fn(ContainerInterface $container): ActorConfig => (function (ActorRuntimeConfiguration $config): ActorConfig {
            return new ActorConfig(
                actorNameToType: $config->actors,
                idleTimeout: $config->idleTimeout,
                scanInterval: $config->scanInterval,
                drainTimeout: $config->drainTimeout,
                drainEnabled: $config->drainEnabled,
                reentrantConfig: $config->reentrantConfig,
                remindersStoragePartitions: $config->remindersStoragePartitions,
            );
        })($container->get(ActorRuntimeConfiguration::class)),
    ActorRuntime::class => autowire()
        ->constructorParameter('actorHandler', get(ActorHandler::class))
        ->constructorParameter('logger', get('dapr.logger'))
        ->constructorParameter('deserializer', get(IDeserializer::class)),
    ActorProxy::class => autowire()->constructorParameter('logger', get('dapr.logger')),
    ApplicationJson::class => autowire(),
    ActorRouteHandler::class => autowire(),
    ConfigRouteHandler::class => autowire(),
    HealthRouteHandler::class => autowire(),
    SubscriptionRouteHandler::class => autowire(),
    App::class => fn(ContainerInterface $container): App => (function () use ($container): App {
        $app = new App(
            container: $container,
            serializer: $container->get('dapr.internal.serializer'),
            deserializer: $container->get(IDeserializer::class),
            psr17Factory: $container->get(HttpFactory::class),
            logger: $container->get('dapr.logger'),
            routeCollector: $container->get(RouteCollector::class),
            middleware: $container->get(HttpMiddlewareConfiguration::class),
            actorRouteHandler: $container->get(ActorRouteHandler::class),
            configRouteHandler: $container->get(ConfigRouteHandler::class),
            healthRouteHandler: $container->get(HealthRouteHandler::class),
            subscriptionRouteHandler: $container->get(SubscriptionRouteHandler::class),
        );
        $app->registerDefaultRoutes();

        return $app;
    })(),
    DeserializationConfig::class => autowire()->constructorParameter('deserializers', get('dapr.deserializers.custom')),
    IDeserializer::class => autowire(Deserializer::class)->constructorParameter('logger', get('dapr.logger')),
    IManageState::class => autowire(StateManager::class),
    ISerializer::class => autowire(Serializer::class)->constructorParameter('logger', get('dapr.logger')),
    ProxyFactory::class => autowire()
        ->constructorParameter('mode', get('dapr.actors.proxy.generation'))
        ->constructorParameter('actorHandler', get(ActorHandler::class)),
    HttpFactory::class => autowire(),
    RouteCollector::class => autowire()
        ->constructorParameter('routeParser', create(Std::class))
        ->constructorParameter('dataGenerator', create(GroupCountBased::class)),
    SerializationConfig::class => autowire()->constructorParameter('serializers', get('dapr.serializers.custom')),
    StateManager::class => autowire()->constructorParameter('deserializer', get(IDeserializer::class)),
    Subscriptions::class => fn(PubSubConfiguration $config): Subscriptions => new Subscriptions($config->subscriptions),
    ReentrancyTokenContext::class => autowire(),
    TokenAuth::class => autowire(),
    Tracing::class => autowire(),
    Transaction::class => autowire(),
    // default application settings
    'dapr.pubsub.default' => 'pubsub',
    'dapr.actors.proxy.generation' => ProxyFactory::GENERATED,
    'dapr.subscriptions' => [],
    'dapr.actors' => [],
    'dapr.actors.idle_timeout' => null,
    'dapr.actors.scan_interval' => null,
    'dapr.actors.drain_timeout' => null,
    'dapr.actors.drain_enabled' => null,
    'dapr.actors.reentrant_config' => null,
    'dapr.actors.reminders_storage_partitions' => null,
    'dapr.actors.cache' => FileCache::class,
    'dapr.http.middleware.request' => [get(Tracing::class), get(TokenAuth::class)],
    'dapr.http.middleware.response' => [get(ApplicationJson::class), get(Tracing::class)],
    'dapr.port' => env('DAPR_HTTP_PORT', '3500'),
    'dapr.serializers.custom' => [],
    'dapr.deserializers.custom' => [],
];
