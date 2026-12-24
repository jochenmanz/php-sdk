<?php

declare(strict_types=1);

$handler = require __DIR__ . '/actors.php';
new Dapr\AppCallback\SapiEmitter()->emit($handler->handle(GuzzleHttp\Psr7\ServerRequest::fromGlobals()));
