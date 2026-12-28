# Pub/sub

Publish an event to a topic, and Dapr delivers it to every app that subscribes to the topic. The message broker, such as
Redis or Kafka, is a component, here `pubsub`.

## Publishing

```php
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);

```

The data is any JSON value or an object of yours. Dapr wraps it in a [CloudEvent](https://cloudevents.io/), a standard envelope
with an ID, a source and a type. To choose these yourself, publish a `CloudEvent`:

```php
use Dapr\PubSub\CloudEvent;

$event = new CloudEvent(id: 'order-1', source: 'shop', type: 'order.placed', data: ['id' => 1]);
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $event);
```

Attributes of your own go into `extensions`, for example `extensions: ['tenantid' => 'acme']`. Their names may contain only lowercase
letters and digits. The subscriber finds them in `$event->event->extensions`.

### Many events in one call

```php
$result = $client->pubsub->publishBulk(pubsubName: 'pubsub', topicName: 'orders', messages: [['id' => 1], ['id' => 2]]);
foreach ($result->failedMessages as $failed) {
    // $failed->error, and $failed->originalMessage, which you can publish again
}
```

Some events can fail while others succeed, so check the result. A failure without details of the single events throws a
`DaprException`.

To give an event an ID, a content type or metadata of its own, wrap it: `['event' => $order, 'metadata' => ['ttlInSeconds' => 60]]`.
An array is read as such a wrapper if it has the key `event` and otherwise only `entryId`, `contentType` or `metadata`. An
event of yours that looks like this has to be wrapped itself.

## Subscribing

A handler class names its topics with an attribute:

```php
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\PubSub\Subscription;

#[Subscription('pubsub', 'orders')]
#[Subscription('pubsub', 'returns')] // several topics are fine
final class OrderHandler implements TopicHandler
{
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        $order = $event->dataAs(Order::class); // or $event->event->data for the decoded JSON
        // ...

        return DeliveryStatus::Success;
    }
}
```

| Host | Register it |
| --- | --- |
| Plain PHP | `->subscriber(OrderHandler::class)` on `DaprAppBuilder` |
| Symfony | nothing to do for an autoconfigured service |
| Laravel | `'subscriptions' => [App\Dapr\OrderHandler::class]` in `config/dapr.php` |

The sidecar then delivers events to your app over HTTP, see [Integration](integration.md). It asks the app for its subscriptions when it
starts, so restart it after a change.

Without an attribute, `DaprAppBuilder::topic()` connects a subscription to a closure or an object, and the same is possible under
`subscriptions` in Symfony and Laravel. Such an entry for the same handler and topic replaces the attribute:

```php
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;

$builder->topic(
    new Subscription('pubsub', 'orders', route: '/receive-order'), // the route is optional
    static function (TopicEvent $event): void {
        error_log("order {$event->event->id}");
    },
);
```

### What the handler receives

`$event->dataAs(Order::class)` builds your class from the payload, by the rules for [typed values](client.md#typed-values).
`$event->event` is the `CloudEvent` with `data`, `id`, `type`, `source`, `dataContentType` and all other attributes. Those without a
property are in `extensions`, also the ones that Dapr adds, such as `traceparent` and, for an event with a TTL, `expiration`. If you publish the
same `CloudEvent` again, it keeps them.  `$event->pubsubName`,
`$event->topic` and `$event->metadata` (the request headers) tell where it came from.

A payload that does not fit the class throws `Dapr\Exceptions\MalformedPayload`, so the event counts as failed and comes
again. A repetition cannot repair it, so catch the exception and return `DeliveryStatus::Drop`.

### What the handler returns

| Return | What Dapr does |
| --- | --- |
| `DeliveryStatus::Success`, or nothing | The event is done. |
| `DeliveryStatus::Retry`, or an exception | Delivers the event again, as set in the [retry policy](#dead-letters-and-retries). Without one, the broker decides, and [Redis forgets the event](#dead-letters-and-retries). |
| `DeliveryStatus::Drop` | Discards the event, or moves it to the dead-letter topic. |

Dapr delivers an event **at least once**, so a handler must cope with a repetition. `$event->event->id` identifies the event.
An event that is not a valid CloudEvent is dropped and logged without calling your handler.

### Dead letters and retries

A dead-letter topic collects the events that were dropped or failed for good:

```php
#[Subscription('pubsub', 'orders', deadLetterTopic: 'orders-dead')]
final class OrderHandler implements TopicHandler { /* ... */ }
```

With Redis as the broker, set one of the two for every topic. Since Dapr 1.17, Redis acknowledges an event also after a failed
delivery, so without them the event is **lost** after its first failure, and after the last retry.

On its own a dead-letter topic gives an event a **single attempt**: Dapr moves the event there after the first failure. To retry first, put a
[resiliency policy](https://docs.dapr.io/operations/resiliency/) next to your components:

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

### Bulk delivery and raw payloads

```php
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;

new Subscription('pubsub', 'orders', bulkSubscribe: new BulkSubscribe(maxMessagesCount: 50, maxAwaitDurationMs: 500));
new Subscription('pubsub', 'legacy', metadata: ['rawPayload' => 'true']); // events that come without a CloudEvent
```

With `bulkSubscribe`, Dapr sends up to `maxMessagesCount` events in one request. Your handler still runs once per event, and
each event has a status of its own.

### Routing rules

[Routing rules](https://docs.dapr.io/developing-applications/building-blocks/pubsub/howto-route-messages/) send events to
different paths depending on their content. Events without a matching rule use the route of the subscription. All of them reach
the same handler. To use different handlers, declare the subscription without one and
[serve the paths yourself](integration.md#handlers), and [check the token](integration.md#routes-of-your-own) there.

```php
new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders', rules: [
    new \Dapr\PubSub\RoutingRule('event.type == "order.paid"', '/orders/paid'),
]);
```

## Receiving events without a web server

A `TopicWorker` is a long-running process that opens a stream to the sidecar for every subscription, much like a queue
worker. Handlers stay the same:

```php
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\PubSub\TopicWorker;

$handler = new DaprAppBuilder()->subscriber(OrderHandler::class)->build();
TopicWorker::inProcess($handler)->run(); // until SIGTERM or SIGINT, or stop()
```

In Symfony and Laravel, run the subscriptions of your configuration with a command:

```bash
php bin/console dapr:topics               # Symfony
php artisan dapr:topics --concurrency=4   # Laravel
```

The worker needs no PHP extension. For how to run it in production, see [Workers](workers.md).

- **No app port:** start the sidecar of a worker without `--app-port`. With one, Dapr also delivers the same subscriptions
  over HTTP, and the two compete for events.
- **Parallelism:** `concurrency` limits the events handled at the same time per topic. In-process, another event proceeds
  only while a handler waits for an SDK call. For handlers that block or compute, use
  `TopicWorker::dispatchingTo('http://127.0.0.1:8080')` or `--dispatch=URL`: the worker then passes each event to the
  app's web server.
- **Long handlers:** in-process, no other event is handled while a handler blocks, for example in a database query. Waiting for an SDK
  call or in `Concurrent::delay()` does not block. Pass longer work on to the web server.
- **Waiting events:** Dapr hands out several events at once (`concurrency` of the Redis component, 10 by default), and the
  time they wait in the worker counts as processing. If the last one is not done within the broker's limit
  (`processingTimeout`, 60 seconds), Dapr ignores the confirmation and delivers it again. For slow handlers, lower the
  component's `concurrency` or raise its limit.
- **Web server down:** a worker that passes events on repeats each one until the web server responds, for up to a minute
  (`timeout`). A restart that takes less loses no event.
- **Stopping:** the worker finishes and confirms the events it is handling. Dapr does not count the others as failed, so the
  broker delivers them again.
- **Restarting:** the worker reads the subscriptions when it connects. Restart it whenever they change, also when it passes
  events on to the web server. Otherwise it keeps using the old routes, and Dapr drops the events that the app does not find.
- **Limits:** [routing rules](#routing-rules) work only over HTTP and are rejected. Bulk subscriptions receive one event at
  a time. Dapr streams payloads only as text, XML, JSON or `application/octet-stream`: an event with another content type,
  such as `application/vnd.shop+json` or `image/png`, arrives without its payload, so the worker logs an error and asks for
  redelivery. The same goes for an event without a payload and content type, because nothing tells whether Dapr left the
  payload out. Metadata of the broker, such as a Kafka key, is not
  streamed. Streaming subscriptions are an alpha API of Dapr.
