<?php

require_once __DIR__.'/vendor/autoload.php';

$app = \Dapr\Examples\App::create(
    configure: fn(\DI\ContainerBuilder $builder) => $builder->addDefinitions([
        'dapr.subscriptions' => [
            new \Dapr\PubSub\Subscription(
                pubsubname: 'orderpubsub',
                topic: 'orders',
                route: '/orders',
            )
        ]
    ])
);

$app->post('/orders', function (\Psr\Http\Message\RequestInterface $request) {
    $data = json_decode($request->getBody()->getContents(), true);
    echo "Subscriber received: " . json_encode($data) . "\n";
    return ['success' => true];
});

echo "=== Dapr Pub/Sub Subscriber Example ===\n";
echo "Listening for messages on topic 'orders'...\n\n";

$app->start();
