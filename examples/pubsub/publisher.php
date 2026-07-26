<?php

require_once __DIR__.'/vendor/autoload.php';

$app = \Dapr\App::create();
$client = $app->Container->get(\Dapr\Client\DaprClient::class);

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

    $client->publishEvent($pubsubName, $topic, $order);
    echo "Published data: " . json_encode($order) . "\n";

    sleep(1);
}

echo "\n=== Publisher completed ===\n";
