<?php

declare(strict_types=1);

/*
 * App that executes work items from a dispatching worker; `WorkflowWorkerTest` runs it on PHP's built-in web server.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Workflow\Runtime\Registry;
use GuzzleHttp\Psr7\ServerRequest;

$registry = new Registry()->activity('Where', static fn(): string => PHP_SAPI);
$handler = new DaprAppBuilder()->workflows($registry)->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
