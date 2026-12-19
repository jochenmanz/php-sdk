<?php

declare(strict_types=1);

/**
 * The smallest complete Dapr app: it saves state, publishes an event, receives it, and serves a method other apps
 * invoke. From the repository root, with the Dapr CLI and its default components (`dapr init`):
 *
 *     dapr run --app-id quickstart --app-port 8080 -- php -S 127.0.0.1:8080 examples/quickstart/index.php
 *     curl -X POST localhost:8080/order -d '{"item":"book"}'     # through your app
 *     dapr invoke --app-id quickstart --method order --data '{"item":"pen"}'   # through Dapr
 */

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
    // Other apps call this through Dapr (`$client->invoke->invoke('quickstart', 'order', ...)`)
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
    // The sidecar delivers every event published to `orders`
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
