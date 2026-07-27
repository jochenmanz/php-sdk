<?php

require_once __DIR__ . '/../../vendor/autoload.php';

$builder = new \DI\ContainerBuilder();
$builder->addDefinitions(__DIR__ . '/../../src/config.php');
$container = $builder->build();
$handler = $container->get(\Dapr\Client\Handlers\PubSubHandler::class);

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

    $handler->publishEvent($pubsubName, $topic, $order);
    echo "Published data: " . json_encode($order) . "\n";

    sleep(1);
}

echo "\n=== Publisher completed ===\n";
