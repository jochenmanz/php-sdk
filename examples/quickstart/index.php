<?php

declare(strict_types=1);


require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\Client\DaprClient;
use Dapr\PubSub\Subscription;
use Dapr\State\StateItem;
use GuzzleHttp\Psr7\ServerRequest;

$client = DaprClient::create();

$handler = new DaprAppBuilder()
    ->daprClient($client)
    ->invocation(
        'order',
        static function (InvocationEvent $call) use ($client): array {
            $order = ['id' => bin2hex(random_bytes(4)), 'item' => $call->data['item'] ?? 'unknown'];
            $client->state->save('statestore', new StateItem($order['id'], $order));
            $client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $order);

            return $order;
        },
        httpMethods: ['POST'],
    )
    ->topic(new Subscription('pubsub', 'orders'), static function (TopicEvent $event) use ($client): DeliveryStatus {
        $id = $event->event->data['id'] ?? null;
        if (!is_string($id) || $id === '') {
            // Retrying cannot fix an event without an order ID: drop it instead of having it redelivered forever
            return DeliveryStatus::DROP;
        }
        $saved = $client->state->get('statestore', $id);
        error_log('received order ' . json_encode($saved->value));

        return DeliveryStatus::SUCCESS;
    })
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
