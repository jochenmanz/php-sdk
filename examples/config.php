<?php

declare(strict_types=1);

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Internal\Caches\FileCache;
use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\PhpDi\PhpDiObjectFactory;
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
use Dapr\Examples\App;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\PubSubConfiguration;
use Dapr\PubSub\Subscriptions;
use Dapr\Routes\ActorRouteHandler;
use Dapr\Routes\ConfigRouteHandler;
use Dapr\Routes\HealthRouteHandler;
use Dapr\Routes\SubscriptionRouteHandler;
use Dapr\State\IManageState;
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
    // HTTP client
    Client::class => fn(ContainerInterface $container): Client => DaprHttpClient::create([
        'base_uri' => 'http://localhost:' . $container->get('dapr.port'),
        'allow_redirects' => false,
        'headers' => [
            'User-Agent' => 'DaprPHPSDK/v1.2',
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ],
    ]),
    // handlers
    StateHandler::class => autowire(),
    ActorHandler::class => autowire()->constructorParameter(
        'reentrancyTokenContext',
        get(ReentrancyTokenContext::class),
    ),
    PubSubHandler::class => autowire(),
    SecretsHandler::class => autowire(),
    BindingHandler::class => autowire(),
    InvokeHandler::class => autowire(),
    ConfigurationHandler::class => autowire(),
    ConversationHandler::class => autowire(),
    CryptoHandler::class => autowire(),
    JobsHandler::class => autowire(),
    LockHandler::class => autowire(),
    MetadataHandler::class => autowire(),
    SidecarHandler::class => autowire(),
    WorkflowHandler::class => autowire(),
    DaprClient::class => autowire()
        ->constructorParameter('jobs', get(JobsHandler::class))
        ->constructorParameter('crypto', get(CryptoHandler::class))
        ->constructorParameter('conversation', get(ConversationHandler::class)),
    HttpMiddlewareConfiguration::class => create(HttpMiddlewareConfiguration::class)->constructor(
        requestMiddleware: get('dapr.http.middleware.request'),
        responseMiddleware: get('dapr.http.middleware.response'),
    ),
    PubSubConfiguration::class => create(PubSubConfiguration::class)->constructor(
        default: get('dapr.pubsub.default'),
        subscriptions: get('dapr.subscriptions'),
    ),
    // SDK wiring
    ActorConfig::class => create(ActorConfig::class)->constructor(
        actors: get('dapr.actors'),
        idleTimeout: get('dapr.actors.idle_timeout'),
        scanInterval: get('dapr.actors.scan_interval'),
        drainTimeout: get('dapr.actors.drain_timeout'),
        drainEnabled: get('dapr.actors.drain_enabled'),
        reentrantConfig: get('dapr.actors.reentrant_config'),
        remindersStoragePartitions: get('dapr.actors.reminders_storage_partitions'),
        cacheClass: get('dapr.actors.cache'),
    ),
    // php-di builds actors, states and caches, so they can type-hint any service in the container
    ObjectFactory::class => autowire(PhpDiObjectFactory::class),
    ActorStateManager::class => autowire(),
    ActorRuntime::class => autowire(),
    ActorProxy::class => autowire(),
    ApplicationJson::class => autowire(),
    ActorRouteHandler::class => autowire(),
    ConfigRouteHandler::class => autowire(),
    HealthRouteHandler::class => autowire(),
    SubscriptionRouteHandler::class => autowire(),
    App::class => autowire()->method('registerDefaultRoutes'),
    IManageState::class => autowire(StateManager::class),
    HttpFactory::class => autowire(),
    RouteCollector::class => autowire()
        ->constructorParameter('routeParser', create(Std::class))
        ->constructorParameter('dataGenerator', create(GroupCountBased::class)),
    Subscriptions::class => fn(PubSubConfiguration $config): Subscriptions => new Subscriptions($config->subscriptions),
    ReentrancyTokenContext::class => autowire(),
    TokenAuth::class => autowire(),
    ActorToken::class => autowire(),
    Tracing::class => autowire(),
    // default application settings
    'dapr.pubsub.default' => 'pubsub',
    'dapr.subscriptions' => [],
    'dapr.actors' => [],
    'dapr.actors.idle_timeout' => null,
    'dapr.actors.scan_interval' => null,
    'dapr.actors.drain_timeout' => null,
    'dapr.actors.drain_enabled' => null,
    'dapr.actors.reentrant_config' => null,
    'dapr.actors.reminders_storage_partitions' => null,
    'dapr.actors.cache' => FileCache::class,
    'dapr.http.middleware.request' => [get(Tracing::class), get(TokenAuth::class), get(ActorToken::class)],
    'dapr.http.middleware.response' => [get(ApplicationJson::class), get(ActorToken::class)],
    'dapr.port' => env('DAPR_HTTP_PORT', '3500'),
];
