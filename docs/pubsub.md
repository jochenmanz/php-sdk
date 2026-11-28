# Pub/sub

Publish with the client; receive through the app callback handler, which the sidecar calls for each event.

## Streaming without an HTTP server

A standalone worker can receive individual messages over Dapr's gRPC alpha subscription API. Install the optional
gRPC dependencies described in the [gRPC guide](grpc.md). This API uses the same endpoint, TLS and API-token settings
as other gRPC clients.

```php
use Dapr\AppCallback\DeliveryStatus;
use Dapr\Client\Grpc\GrpcConnection;
use Dapr\PubSub\StreamingMessage;
use Dapr\PubSub\StreamingSubscription;

$subscription = StreamingSubscription::connect(
    GrpcConnection::fromEnvironment(),
    'pubsub',
    'orders',
    deadLetterTopic: 'orders-dead',
);

try {
    while ($subscription->processNext(static function (StreamingMessage $message): DeliveryStatus {
        $order = $message->json(); // Throws for invalid JSON; data remains available as raw bytes.
        // Process the order idempotently before returning success.
        return DeliveryStatus::SUCCESS;
    })) {
    }
} finally {
    $subscription->cancel();
}
```

`processNext()` blocks until one delivery or the stream ends. Return `SUCCESS`, `RETRY` or `DROP` explicitly; the SDK
sends the corresponding acknowledgement. A handler or JSON-decoding exception requests retry and propagates to the
caller. If writing an acknowledgement fails, the SDK does not replay the handler locally. Broker redelivery remains
possible, so handlers must be idempotent.

Configure an inbound Dapr resiliency retry policy for the pub/sub component when you rely on `RETRY`. Actual
redelivery and dead-letter behavior depend on that policy and the broker component; the SDK sends the requested
status but does not implement its own retry loop. The integration configuration includes a bounded example in
`tests/integration/components/resiliency.yaml`.

`StreamingMessage` preserves the raw data bytes, CloudEvent attributes and extension fields. `json()` is an optional
decoding helper. Subscription `metadata` contains component options, while `rpcMetadata` contains additional gRPC
headers. The connection supplies authentication. The Dapr 1.19 stream has no bulk-delivery or routing-rule fields;
use HTTP callbacks for those capabilities.

Streams have no implicit overall deadline. The subscription owner must cancel on shutdown; cancellation during a
handler waits for its explicit result before closing. There is no automatic reconnect: a terminal error is surfaced
to the caller, which can apply its own backoff and open a new subscription.

PHP's native gRPC read blocks PHP signal dispatch while an idle stream waits for a message. Calling `cancel()` from
a signal handler therefore cannot interrupt an unbounded idle read immediately. For a signal-managed worker, use
`StreamingSubscription::connect(..., timeout: 5.0)` to bound this wait. The optional deadline covers the whole stream,
not each read. On expiry, a pending cancellation can complete; otherwise the client reports gRPC deadline-exceeded
(status 4). The worker must deliberately open a new subscription if it wants to keep consuming. A finite deadline
does not replay a handler locally, but broker redelivery is still possible.

## Publishing

```php
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);

$result = $client->pubsub->publishBulk(pubsubName: 'pubsub', topicName: 'orders', messages: [['id' => 1], ['id' => 2]]);
if ($result->hasFailedMessages()) { /* $result->failedMessages: retry those */ }
```

Bulk publishing sends each array as the event payload. An array with an `event` key and only the optional
`entryId`, `contentType`, and `metadata` keys is an explicit envelope. An `event` key alongside other
business fields stays part of the payload. To send a payload that itself matches the envelope shape,
nest it under the envelope's `event` key.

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

