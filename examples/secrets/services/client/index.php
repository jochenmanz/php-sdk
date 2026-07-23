<?php

use Dapr\Client\DaprClient;

$app->get(
    '/run',
    function (DaprClient $client) {
        return $client->getSecret('kubernetes', 'list-secrets');
    }
);
