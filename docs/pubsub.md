# Pub/sub

Publish with the client; receive through the app callback handler, which the sidecar calls for each event.

## Publishing

```php
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);

$result = $client->pubsub->publishBulk(pubsubName: 'pubsub', topicName: 'orders', messages: [['id' => 1], ['id' => 2]]);
if ($result->hasFailedMessages()) { /* $result->failedMessages: retry those */ }
```

To publish to one topic repeatedly, `new \Dapr\PubSub\Topic('pubsub', 'orders', $client->pubsub, $logger)->publish($event)`
binds the names once. A `CloudEvent` object is sent as `application/cloudevents+json`.

## Subscribing

```php
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->topic(
        new \Dapr\PubSub\Subscription('redis-pubsub', 'my-topic', '/receive-message'),
        static function (\Dapr\AppCallback\TopicEvent $event): \Dapr\AppCallback\DeliveryStatus {
            // do something with $event->event, the CloudEvent
            return \Dapr\AppCallback\DeliveryStatus::SUCCESS;
        },
    )
    ->build();
```

The handler answers `/dapr/subscribe` and the `/receive-message` delivery. Mount it as shown in
[Hosting the app callbacks](hosting.md#hosting-the-app-callbacks); Symfony and Laravel take the same subscriptions
from configuration. A handler is a closure, a `TopicHandler` object, or a class name your container builds.

### The event and the answer

`TopicEvent::$event` is the `CloudEvent`: `->data` is the decoded payload, `->id`, `->type`, `->source` and
`->data_content_type` its attributes. `$pubsubName`, `$topic` and `$metadata` (the request headers) say where it came
from. What the handler returns decides what the sidecar does next:

| Return | Sidecar |
| --- | --- |
| `DeliveryStatus::SUCCESS`, or nothing | acknowledges the event |
| `DeliveryStatus::RETRY` | redelivers it, following the component's retry policy |
| `DeliveryStatus::DROP` | discards it, or moves it to the dead-letter topic when one is set |
| the handler throws | answers `500`, so the event is redelivered like `RETRY` |

A body that is not a CloudEvent cannot be fixed by redelivery, so it is answered with `DROP` without calling the
handler. Handlers must be idempotent: the sidecar delivers at least once.

### Dead letters, raw payloads and bulk delivery

```php
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;

new Subscription(
    'pubsub',
    'orders',
    deadLetterTopic: 'orders-dead',                    // where DROP and exhausted retries go
    metadata: ['rawPayload' => 'true'],                // events published without a CloudEvent envelope
    bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 500),
);
```

With `bulkSubscribe` the sidecar sends up to `maxMessagesCount` events in one request. The handler is still called
once per event, with `TopicEvent::$entryId` set, and each event gets its own status, so one failing entry is retried
without the others.

### Routing rules

Route events by their content with
[routing rules](https://docs.dapr.io/developing-applications/building-blocks/pubsub/howto-route-messages/): each
rule's path reaches the same handler, and the rest goes to the subscription's route.

```php
new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders', rules: [
    new \Dapr\PubSub\RoutingRule('event.type == "order.paid"', '/orders/paid'),
]);
```

