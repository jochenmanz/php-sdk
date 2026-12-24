<?php

declare(strict_types=1);

use Dapr\Actors\ObjectFactory;
use Dapr\Bridge\PhpDi\PhpDiObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Dapr\Client\Internal\ReentrancyTokenContext;
use Dapr\Client\Internal\Transport\CurlTransport;
use Dapr\Client\Internal\Transport\SidecarTransport;
use Dapr\Client\SidecarConfig;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function DI\autowire;
use function DI\get;

// PHP-DI finds out by itself how to build the other classes.
return [
    LoggerInterface::class => autowire(NullLogger::class),
    SidecarTransport::class => static fn(): SidecarTransport => new CurlTransport(SidecarConfig::fromEnvironment()),
    ActorHandler::class => autowire()->constructorParameter('reentrancy', get(ReentrancyTokenContext::class)),
    ObjectFactory::class => autowire(PhpDiObjectFactory::class),
];
