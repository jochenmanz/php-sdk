# Testing

Test code that uses Dapr in ordinary unit tests: `FakeSidecar` stands in for the sidecar, and `WorkflowTester` runs
workflows with a clock that you control. Neither needs Dapr, Docker or a network.

```php
use Dapr\Testing\FakeSidecar;

$sidecar = new FakeSidecar();
$checkout = new Checkout($sidecar->client()); // your class, which takes a DaprClient

$checkout->placeOrder('book');

self::assertSame('book', $sidecar->client()->state->get('statestore', 'order-1')->value['item']);
self::assertSame(['id' => 'order-1'], $sidecar->published('orders')[0]->data);
```

`client()` returns a real `DaprClient`, so encoding, typed results and exceptions are those of production. In Symfony and
Laravel, put it into the container in place of `Dapr\Client\DaprClient`. In Symfony, do this in the test container and before the
client is used.

## What the fake sidecar does

| API | Behavior |
| --- | --- |
| State: get, bulk get, save, delete, transaction | Kept in memory per state store. A stale ETag fails as it does in Dapr, so you can test `EtagConflict`. TTLs and queries are not simulated. |
| Actor state | Kept in memory per actor, for the actors that you host in the test. |
| Publish, bulk publish | Recorded; read them with `published()`. They are not delivered to your handlers. |
| Everything else over HTTP, including calls to actors | Returns what you set with `respond()` or `respondToInvoke()`. A call without an answer throws a `LogicException` that names the request. |
| Operations over gRPC, such as `jobs->list()` | Return the fields you set with `respondToRpc()`, checked against Dapr's message definition. |

```php
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;

$sidecar
    ->respondToInvoke('billing', 'total', ['amount' => 5])                             // sent as JSON
    ->respondToInvoke('billing', 'refund', new Response(422, [], 'already refunded'))  // fails with a DaprException
    ->respondToInvoke('billing', 'echo', fn(RecordedRequest $request) => $request->json())
    ->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x'])                    // any API, by path
    ->respond('POST', '/v1.0/publish/pubsub/orders', new SidecarUnavailable('down'))   // a failure instead of the simulation
    ->respondOnce('POST', '/v1.0/state/statestore', new Response(409))                 // only the next save: EtagConflict
    ->respondToRpc('dapr.proto.runtime.v1.Dapr/ListJobs', ['jobs' => [['name' => 'nightly']]]);
```

`$sidecar->requests` lists every HTTP call with its method, path, query, headers and body, and `$sidecar->rpcs` every gRPC
call.

## Callback handlers

A handler is a plain object. Call it with an event:

```php
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\CloudEvent;

$event = new CloudEvent(id: '1', source: 'test', type: 'order', data: ['id' => 'order-1']);
$status = $orderHandler->handle(new TopicEvent('pubsub', 'orders', $event));
```

To test the subscription and its route too, pass a request to the app handler, as the sidecar would:

```php
use GuzzleHttp\Psr7\ServerRequest;

$app = new \Dapr\AppCallback\DaprAppBuilder()
    ->daprClient($sidecar->client())
    ->subscriber(OrderHandler::class)
    ->build();
$response = $app->handle(new ServerRequest(
    'POST',
    '/dapr/pubsub/pubsub/orders', // the default route: /dapr/pubsub/{component}/{topic}
    ['Content-Type' => 'application/cloudevents+json'],
    '{"specversion":"1.0","id":"1","source":"test","type":"order","data":{"id":"order-1"}}',
));
self::assertSame('{"status":"SUCCESS"}', (string) $response->getBody());
```

## Actors

Create the actor with its state and call its methods. The state is plain memory here:

```php
$counter = new Counter('customer-7', new CountState($sidecar->client()->actor, new \Psr\Log\NullLogger()));
$counter->increment(5);
self::assertSame(5, $counter->get());
```

To test what an actor saves, host it and call it as the sidecar would. A call sees what the calls before it have saved:

```php
use GuzzleHttp\Psr7\ServerRequest;

$app = new \Dapr\AppCallback\DaprAppBuilder()
    ->daprClient($sidecar->client())
    ->actors(['Counter' => Counter::class])
    ->build();
$app->handle(new ServerRequest('PUT', '/actors/Counter/customer-7/method/increment', body: '5'));
$response = $app->handle(new ServerRequest('PUT', '/actors/Counter/customer-7/method/get'));
self::assertSame('5', (string) $response->getBody());
```

An actor that creates timers or reminders needs a connection to the fake sidecar first:

```php
use Dapr\Actors\ActorReference;

$sidecar->respond('POST', '/v1.0/actors/Cart/customer-7/reminders/expire', null);
$cart->init($sidecar->client()->actor, new ActorReference('customer-7', 'Cart'));
$cart->open();
self::assertSame('24h0m0s0us', $sidecar->requests[0]->json()['dueTime']);
```

For code that calls an actor, set the answer:

```php
$sidecar->respond('POST', '/v1.0/actors/Counter/customer-7/method/get', 5);
```

## Workflows

`WorkflowTester` uses the engine of the real worker and replays the workflow on every turn, so a workflow that breaks the
[rules](workflows.md#rules-for-workflow-code) fails in the test as well:

```php
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\ActivityContext;

$tester = new WorkflowTester($registry) // your real workflows and activities
    ->fakeActivity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1');

$checkout = $tester->start('Checkout', ['id' => 7]); // runs until it waits for an event or a timer
$checkout->raiseEvent('approved');
$checkout->finish(); // fires the remaining timers one after the other

self::assertSame('receipt-1', $checkout->output());
self::assertSame(['id' => 7], $tester->activityCalls('Charge')[0]->input);
```

- **Fakes:** replace the activities that have side effects, and those of other apps. `fakeWorkflow()` does the same for
  child workflows. A fake that throws makes the call fail, but a failed PHPUnit assertion in a fake ends the test.
- **Shared history:** a workflow that [shares its history](workflows.md#sharing-the-history) appears there with the app ID
  `app-under-test`.
- **Time:** activities take none. `$tester->advance(3600)` lets an hour pass, for example to test a timeout.
- **Results:** `$checkout->status()`, `failure()` and `customStatus()` tell how it went. `$tester->instances('Ship')` finds
  child workflows and workflows that were started independently.
- **Deployments:** `$tester->deploy($newRegistry)` replaces the code while workflows are running. Use it to test a
  [changed workflow](workflows.md#changing-a-workflow).
- **Frameworks:** in Symfony and Laravel, take the `Dapr\Workflow\Registry` from the container.

The tester does not check message sizes, access policies or whether another app has the workflow that you call.
