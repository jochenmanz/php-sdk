<?php

declare(strict_types=1);

/*
 * App that executes work items from a dispatching worker; `DispatchingWorkerTest` runs it on PHP's built-in web server.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$handler = new DaprAppBuilder()->workflows(require __DIR__ . '/workflow-registry.php')->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
