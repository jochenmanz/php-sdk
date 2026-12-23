<?php

declare(strict_types=1);

use Dapr\Client\DaprClient;

require_once __DIR__ . '/../../vendor/autoload.php';

$client = DaprClient::create();
$client->sidecar->awaitStarted();

$apiKey = $client->secret->get('vault', 'api-key')['api-key'];
$password = $client->secret->get('vault', 'database:password')['database:password'];

// Never print real secrets.
printf("The API key has %d characters, the password %d.\n", strlen($apiKey), strlen($password));
