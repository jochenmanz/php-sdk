<?php

declare(strict_types=1);

/*
 * Registers the Dapr provider on a bare container and builds the client and the app handler, without the framework.
 */

use Dapr\AppCallback\DaprAppHandler;
use Dapr\Bridge\Laravel\DaprServiceProvider;
use Dapr\Client\DaprClient;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

require "$argv[1]/vendor/autoload.php";

$app = new Container();
$app->instance('config', new Repository());
$app->instance(LoggerInterface::class, new NullLogger());
new DaprServiceProvider($app)->register();
$app->make(DaprClient::class);
$app->make(DaprAppHandler::class);
echo "The Laravel provider works\n";
