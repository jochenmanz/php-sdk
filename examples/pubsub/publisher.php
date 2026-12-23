<?php

declare(strict_types=1);

use Dapr\Client\DaprClient;

require_once __DIR__ . '/../../vendor/autoload.php';

$client = DaprClient::create();
$client->sidecar->awaitStarted();

for ($id = 1; $id <= 5; $id++) {
    $client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => $id, 'item' => 'book']);
    echo "published order {$id}\n";
}
