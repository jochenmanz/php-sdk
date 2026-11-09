<?php

require_once __DIR__ . '/../../vendor/autoload.php';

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
    error_log("Subscriber received: " . json_encode($data));
    return ['success' => true];
});

$app->setEmitter(new \Dapr\Examples\SapiEmitter());
$app->start();
