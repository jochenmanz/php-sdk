<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Client\DaprClient;
use Dapr\Concurrency\Concurrent;
use Dapr\State\StateItem;
use GuzzleHttp\Psr7\ServerRequest;

$client = DaprClient::create();

$handler = new DaprAppBuilder()
    ->invocation('order', static function (InvocationEvent $call) use ($client): array {
        $order = ['id' => bin2hex(random_bytes(4)), 'item' => $call->data['item'] ?? 'unknown'];
        $order['total'] = $client->invoke->invoke('billing', 'charge', $order);
        Concurrent::all(
            static fn() => $client->state->save('statestore', new StateItem($order['id'], $order)),
            static fn() => $client->pubsub->publish('pubsub', 'orders', $order),
        );

        return $order;
    }, httpMethods: ['POST'])
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
