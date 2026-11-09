<?php

use Dapr\Client\AppId;
use Dapr\Client\Handlers\InvokeHandler;

$app->get(
    '/run',
    function (InvokeHandler $handler) {
        return $handler->invokeMethod('GET', new AppId('secrets'), 'list-secrets');
    }
);
