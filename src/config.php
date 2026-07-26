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
use Dapr\Serialization\ISerializer;
use Dapr\Serialization\SerializationConfig;
use Dapr\Serialization\Serializer;
use Dapr\State\IManageState;
use Dapr\State\Internal\Transaction;
use Dapr\State\StateManager;
use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;
use GuzzleHttp\Psr7\HttpFactory;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use DI\FactoryInterface;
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
    \Dapr\Client\DaprClient::class => fn(ContainerInterface $container): \Dapr\Client\DaprClient => \Dapr\Client\DaprClient::clientBuilder()
        ->withDeserializationConfig($container->get(DeserializationConfig::class))
        ->withSerializationConfig($container->get(SerializationConfig::class))
        ->withLogger($container->get('dapr.logger'))
        ->useHttpClient('http://localhost:' . $container->get('dapr.port'))
        ->build(),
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
        ->constructorParameter('client', get(\Dapr\Client\DaprClient::class))
        ->constructorParameter('logger', get('dapr.logger'))
        ->constructorParameter('deserializer', get(IDeserializer::class)),
    ActorProxy::class => autowire()->constructorParameter('logger', get('dapr.logger')),
    ApplicationJson::class => autowire(),
    App::class => fn(ContainerInterface $container): App => (function () use ($container): App {
        $app = new App(
            container: $container,
            factory: $container->get(FactoryInterface::class),
            serializer: $container->get('dapr.internal.serializer'),
            psr17Factory: $container->get(HttpFactory::class),
            logger: $container->get('dapr.logger'),
            routeCollector: $container->get(RouteCollector::class),
            middleware: $container->get(HttpMiddlewareConfiguration::class),
        );
        $app->registerDefaultRoutes();

        return $app;
    })(),
    DeserializationConfig::class => autowire()->constructorParameter('deserializers', get('dapr.deserializers.custom')),
    IDeserializer::class => autowire(Deserializer::class)->constructorParameter('logger', get('dapr.logger')),
    IManageState::class => autowire(StateManager::class),
    ISerializer::class => autowire(Serializer::class)->constructorParameter('logger', get('dapr.logger')),
    ProxyFactory::class => autowire()->constructorParameter('mode', get('dapr.actors.proxy.generation')),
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
