<?php

declare(strict_types=1);

use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\Cache\MemoryCache;
use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\PhpDi\PhpDiObjectFactory;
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
use Dapr\Client\Internal\ReentrancyTokenContext;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use function DI\autowire;
use function DI\create;
use function DI\get;

return [
    'dapr.log.level' => LogLevel::WARNING,
    'dapr.log.handler' => [
        create(ErrorLogHandler::class)->constructor(level: get('dapr.log.level')),
    ],
    'dapr.log.processor' => [create(PsrLogMessageProcessor::class)],
    'dapr.logger' => create(Logger::class)->constructor('DAPR', get('dapr.log.handler'), get('dapr.log.processor')),
    LoggerInterface::class => create(Logger::class)->constructor(
        'APP',
        get('dapr.log.handler'),
        get('dapr.log.processor'),
    ),
    \Dapr\Client\Internal\Transport\SidecarTransport::class => fn(): \Dapr\Client\Internal\Transport\SidecarTransport => new \Dapr\Client\Internal\Transport\CurlTransport(
        \Dapr\Client\SidecarConfig::fromEnvironment(),
    ),
    StateHandler::class => autowire(),
    ActorHandler::class => autowire()->constructorParameter(
        'reentrancy',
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
    DaprClient::class => static fn(ContainerInterface $container): DaprClient => DaprClient::over(
        $container->get(\Dapr\Client\Internal\Transport\SidecarTransport::class),
        reentrancy: $container->get(ReentrancyTokenContext::class),
    ),
    ActorConfig::class => create(ActorConfig::class)->constructor(
        actors: get('dapr.actors'),
        idleTimeout: get('dapr.actors.idle_timeout'),
        scanInterval: get('dapr.actors.scan_interval'),
        drainTimeout: get('dapr.actors.drain_timeout'),
        drainEnabled: get('dapr.actors.drain_enabled'),
        reentrantConfig: get('dapr.actors.reentrant_config'),
        remindersStoragePartitions: get('dapr.actors.reminders_storage_partitions'),
        cacheClass: get('dapr.actors.cache'),
        keepActive: get('dapr.actors.keep_active'),
    ),
    ObjectFactory::class => autowire(PhpDiObjectFactory::class),
    ActorProxy::class => autowire(),
    ReentrancyTokenContext::class => autowire(),
    'dapr.actors' => [],
    'dapr.actors.idle_timeout' => null,
    'dapr.actors.scan_interval' => null,
    'dapr.actors.drain_timeout' => null,
    'dapr.actors.drain_enabled' => null,
    'dapr.actors.reentrant_config' => null,
    'dapr.actors.reminders_storage_partitions' => null,
    'dapr.actors.cache' => MemoryCache::class,
    'dapr.actors.keep_active' => false,
];
