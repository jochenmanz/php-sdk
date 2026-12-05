# Pub/sub

Publish with `$client->pubsub`; receive through `DaprAppHandler` callbacks (HTTP) or, for standalone workers without an
HTTP server, through `StreamingSubscription` (optional gRPC).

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

The result lists the entries the sidecar reported as failed, with their original messages, even when the HTTP call
itself failed. A failure that names no entries (an unreachable sidecar, a non-JSON or malformed error body) is thrown
as a `DaprException`, as a failed single `publish()` is.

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

### The event and the answer

`TopicEvent::$event` is the `CloudEvent`: `->data` is the decoded payload, and `->id`, `->type`, `->source` and
`->data_content_type` are its attributes. `$pubsubName`, `$topic` and `$metadata` (request headers) identify the source.
What the handler returns tells the sidecar how to acknowledge the event:

| Return | Sidecar |
| --- | --- |
| `DeliveryStatus::SUCCESS`, or nothing | acknowledges the event |
| `DeliveryStatus::RETRY` | redelivers it, following the component's retry policy |
| `DeliveryStatus::DROP` | discards it, or moves it to the dead-letter topic when configured |
| the handler throws | answers `500`, so the event is redelivered like `RETRY` |

A body that is not a valid CloudEvent cannot be fixed by redelivery, so it is answered with `DROP` without calling the
handler. Handlers must be idempotent: the sidecar delivers at least once.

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

## Streaming without an HTTP server

A standalone worker can consume individual messages over Dapr's gRPC alpha streaming subscription API. Install the
optional gRPC dependencies described in [gRPC client](client.md#grpc-client). The stream reuses the same endpoint, TLS
and `DAPR_API_TOKEN` configuration as other gRPC clients.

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
        $order = $message->json(); // throws on invalid JSON; raw bytes stay on $message->data
        // process idempotently before acknowledging
        return DeliveryStatus::SUCCESS;
    })) {
    }
} finally {
    $subscription->cancel();
}
```

- `processNext()` blocks until one delivery arrives or the stream ends. Return `SUCCESS`, `RETRY` or `DROP` explicitly.
  A handler or JSON-decoding exception sends `RETRY` and rethrows. Configure an inbound Dapr resiliency retry policy
  when relying on `RETRY`.
- `StreamingMessage` keeps raw data bytes, CloudEvent attributes and extension fields; `json()` is an optional decoder.
  Pass broker options in `metadata` and gRPC headers in `rpcMetadata`. The Dapr 1.19 stream does not support bulk
  delivery or routing rules—use HTTP callback subscriptions for those.
- Streams have no automatic reconnect and no implicit deadline: surface errors to your own backoff/reconnect loop and
  always call `cancel()` on shutdown (cancelling mid-handler waits for its return value before closing).
- Because PHP's blocking gRPC read defers PHP signal dispatch while idle, pass a finite `timeout` (for example
  `StreamingSubscription::connect(..., timeout: 5.0)`) in signal-managed workers. The deadline applies to the whole
  stream; on expiry, handle pending shutdown or open a fresh subscription.
