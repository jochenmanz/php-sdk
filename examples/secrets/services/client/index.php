<?php

use Dapr\Client\Handlers\SecretsHandler;

$app->get(
    '/run',
    function (SecretsHandler $handler) {
        return $handler->getSecret('kubernetes', 'list-secrets');
    }
);
