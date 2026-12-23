<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$handler = require __DIR__ . '/handler.php';

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
