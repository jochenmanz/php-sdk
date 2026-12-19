<?php

require_once __DIR__ . '/../../vendor/autoload.php';

$client = \Dapr\Client\DaprClient::create(timeout: 2.0, connectTimeout: 1.0);
$client->sidecar->awaitSidecarStarted(retryIntervalMs: 1000, maxRetries: 30);

$pubsubName = 'orderpubsub';
$topic = 'orders';

echo "=== Dapr Pub/Sub Publisher Example ===\n\n";

for ($i = 1; $i <= 10; $i++) {
    $order = [
        'orderId' => $i,
        'product' => 'Product ' . $i,
        'quantity' => $i * 10,
        'timestamp' => date('c')
    ];

    $client->pubsub->publish($pubsubName, $topic, $order);
    echo "Published data: " . json_encode($order) . "\n";

    sleep(1);
}

echo "\n=== Publisher completed ===\n";
