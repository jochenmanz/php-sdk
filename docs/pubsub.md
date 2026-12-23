# Pub/sub

Publish with `$client->pubsub`; receive through `DaprAppHandler` callbacks (HTTP).

## Publishing

```php
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);

$result = $client->pubsub->publishBulk(pubsubName: 'pubsub', topicName: 'orders', messages: [['id' => 1], ['id' => 2]]);
if ($result->hasFailedMessages()) {
    // inspect and retry $result->failedMessages
}
```

Bulk publishing sends each array as the event payload. An array with an `event` key and only the optional `entryId`,
`contentType` and `metadata` keys is treated as an explicit envelope; an `event` key alongside other business fields
stays part of the payload. To send a payload that itself matches the envelope shape (an `event` key and nothing but
`entryId`, `contentType` and `metadata`), nest it under `event`: it is always read as an envelope.

The result lists every entry the sidecar reported as failed alongside its original message, even when the HTTP call
itself returned an error status. Failures without per-entry details (an unreachable sidecar, non-JSON body, or malformed
error payload) throw a `DaprException`, matching single `publish()`.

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

The handler serves `/dapr/subscribe` and the `/receive-message` delivery route. Mount it as shown in
[Hosting the app callbacks](hosting.md#hosting-the-app-callbacks); Symfony and Laravel configure the same subscriptions.
A handler is a closure, a `TopicHandler` object, or a class name your container builds.

A handler class can declare its topic subscriptions with the `Subscription` attribute. It accepts the same arguments
and is repeatable:

```php
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\PubSub\Subscription;

#[Subscription('pubsub', 'orders', deadLetterTopic: 'orders-dead')]
#[Subscription('pubsub', 'returns')]
final class OrderHandler implements TopicHandler
{
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $order = $event->dataAs(Order::class);

        return DeliveryStatus::SUCCESS;
    }
}
```

| Host | Register it |
| --- | --- |
| Plain PHP | `->subscriber(OrderHandler::class)` on `DaprAppBuilder` |
| Symfony | nothing to do for an autoconfigured service |
| Laravel | `'subscriptions' => [App\Dapr\OrderHandler::class]` in `config/dapr.php` |

To change a declared topic for one app, configure the same topic for the same handler under `dapr.subscriptions`: that
entry takes the attribute's place.

### Typed payloads

`$event->dataAs(Order::class)` hydrates the payload into your class following the rules in
[typed responses](client.md#serialization-and-typed-responses). `InvocationEvent`, `JobEvent`, and `BindingEvent` expose
the same method. A payload that fails hydration throws `Dapr\Exceptions\Http\MalformedPayload`:

- An invoked method returns `400` to the caller.
- An event, job, or binding counts as failed, like any uncaught exception. For topic events, catch `MalformedPayload`
  and return `DeliveryStatus::DROP`, because redelivery cannot fix an invalid payload.

### Events and acknowledgment

`TopicEvent::$event` is the `CloudEvent`: `->data` holds the decoded payload, and `->id`, `->type`, `->source`, and
`->data_content_type` hold its attributes. `$pubsubName`, `$topic`, and `$metadata` (request headers) identify the
origin. The handler's return value tells the sidecar how to acknowledge the event:

| Return | Sidecar behavior |
| --- | --- |
| `DeliveryStatus::SUCCESS`, or nothing | Acknowledges the event |
| `DeliveryStatus::RETRY` | Redelivers according to the [retry policy](#dead-letters-raw-payloads-and-bulk-delivery) if configured, otherwise via the broker. With a dead-letter topic and no retry policy, the event is dead-lettered after one attempt. |
| `DeliveryStatus::DROP` | Discards the event, or routes it to the dead-letter topic if configured |
| Handler throws | Returns `500`, triggering redelivery like `RETRY` |

A body that is not a valid CloudEvent cannot be fixed by redelivery, so the handler responds with `DROP` without
invoking your callback. Handlers must be idempotent: the sidecar provides at-least-once delivery.

### Dead letters, raw payloads and bulk delivery

```php
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;

new Subscription(
    'pubsub',
    'orders',
    deadLetterTopic: 'orders-dead', // where DROP and exhausted retries go
    metadata: ['rawPayload' => 'true'], // events published without a CloudEvent envelope
    bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 500),
);
```

A dead-letter topic alone gives an event a single attempt: Dapr moves it there after the first failure. To retry first, add
a [resiliency policy](https://docs.dapr.io/operations/resiliency/) next to the components:

```yaml
apiVersion: dapr.io/v1alpha1
kind: Resiliency
metadata:
  name: redeliver
spec:
  policies:
    retries:
      redeliver:
        policy: constant
        duration: 5s
        maxRetries: 3      # after the first attempt
  targets:
    components:
      pubsub:              # the component's name
        inbound:
          retry: redeliver
```

With `bulkSubscribe`, the sidecar sends up to `maxMessagesCount` events in one request. Your handler still runs once per
event with `TopicEvent::$entryId` set, and each entry receives its own status so one failing message is retried without
the others.

### Routing rules

Route events by content with
[routing rules](https://docs.dapr.io/developing-applications/building-blocks/pubsub/howto-route-messages/): each rule's
path reaches the same handler, and unmatched events fall through to the subscription's default route.

```php
new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders', rules: [
    new \Dapr\PubSub\RoutingRule('event.type == "order.paid"', '/orders/paid'),
]);
```
