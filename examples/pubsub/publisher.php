<?php

require_once __DIR__ . '/../../vendor/autoload.php';

$builder = new \DI\ContainerBuilder();
$builder->addDefinitions(__DIR__ . '/../config.php');
$container = $builder->build();
$handler = $container->get(\Dapr\Client\Handlers\PubSubHandler::class);

$http = $container->get(\GuzzleHttp\Client::class);
for ($attempt = 0; $attempt < 30; $attempt++) {
    try {
        $http->get('/v1.0/healthz/outbound', ['timeout' => 1]);
        break;
    } catch (\GuzzleHttp\Exception\GuzzleException $exception) {
        if ($attempt === 29) {
            throw $exception;
        }
        sleep(1);
    }
}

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
