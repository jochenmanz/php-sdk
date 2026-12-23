<?php

declare(strict_types=1);

/*
 * Compiles a container with the Dapr bundle and builds the client and the app handler, without the framework bundle.
 */

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Symfony\DaprBundle;
use Dapr\Client\DaprClient;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;

require "$argv[1]/vendor/autoload.php";

$container = new ContainerBuilder();
foreach (['kernel.debug' => false, 'kernel.cache_dir' => sys_get_temp_dir(), 'kernel.build_dir' => sys_get_temp_dir()] as $name => $value) {
    $container->setParameter($name, $value);
}
$container->register(LoggerInterface::class, NullLogger::class);
$bundle = new DaprBundle();
$container->registerExtension($bundle->getContainerExtension());
$container->loadFromExtension('dapr', []);
$bundle->build($container);
foreach (['client' => DaprClient::class, 'handler' => DaprAppHandler::class] as $alias => $class) {
    $container->setAlias("smoke.$alias", $class)->setPublic(true);
}
$container->compile(true);
$container->get('smoke.client');
$container->get('smoke.handler');
echo "The Symfony bundle works\n";
