<?php

declare(strict_types=1);

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$registry = require __DIR__ . '/workflows.php';
$handler = new DaprAppBuilder()->workflows($registry)->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
