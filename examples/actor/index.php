<?php

declare(strict_types=1);

use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$handler = require __DIR__ . '/handler.php';

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
