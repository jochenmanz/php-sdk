# Creating a Dapr Client

```php
$client = \Dapr\Client\DaprClient::create();

$client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
```

The client groups its calls by building block: `state`, `actor`, `pubsub`, `secret`, `binding`, `invoke`, `sidecar`,
`workflow`, `configuration`, `lock`, `metadata`, `jobs`, `crypto`, `conversation`, `binaryStore`, `search` and `vector`.

`create()` finds the sidecar the way every Dapr SDK does: `DAPR_HTTP_ENDPOINT` when it is set (such as
`https://dapr.example.com`), otherwise `http://localhost:$DAPR_HTTP_PORT` (default 3500). `Dapr\Client\SidecarConfig`
reads the HTTP settings and `DAPR_API_TOKEN`. It looks in the process environment first, then in `$_SERVER` and `$_ENV`,
where a framework's `.env` loader may put them.

| Setting | Default | Argument of `create()` |
| --- | --- | --- |
| Whole-call timeout | 60 s (the deprecated configuration stream is exempt) | `timeout: 10.0`, or `null` for none |
| Connect timeout | 5 s | `connectTimeout: 2.0` |
| Retries | none | `retries: 3`: retries GET, PUT, DELETE, HEAD and OPTIONS calls with seekable bodies that got no response (connection refused, dropped or timed out before any reply) or a `503`, with exponential backoff. A response that timed out while arriving is not retried: the sidecar already served the call. Service invocation, actor calls, output bindings, configuration registration and configuration unsubscribe are excluded. A delete with an ETag is retried only after a `503`: when its answer is lost it may have worked, and a repeat could report a conflict that never was. |
| Logging | none | `logger: $psr3Logger`: one debug line per call with method, path (no query values), status and duration. Transport failures include the exception class. |
| API token | `DAPR_API_TOKEN` | |

```php
$client = \Dapr\Client\DaprClient::create(logger: $logger, timeout: 10.0, retries: 3);

// Any other transport setting: build the Guzzle client yourself.
$client = \Dapr\Client\DaprClient::create(httpClient: \Dapr\Client\DaprHttpClient::create([
    'base_uri' => 'http://localhost:3501',
    'timeout' => 10.0,
    'connect_timeout' => 2.0,
    'handler' => $stackWithYourGuzzleMiddleware,
]));
```

`DaprHttpClient::create()` disables redirects by default. You can set `allow_redirects` for requests without a
`dapr-api-token` header. Requests carrying a Dapr token always disable redirects and Guzzle wire debugging.
Use relative request URIs when calling the authenticated Guzzle client directly so requests go to its configured
sidecar.

Retries of calls the sidecar makes to other apps and components are configured in Dapr, with a
[resiliency policy](https://docs.dapr.io/operations/resiliency/). The handlers reach the sidecar through a
`Dapr\Client\Transport\SidecarTransport`; `GuzzleTransport` is the default, and `create(transport: ...)` swaps it.

The few operations that Dapr offers only over gRPC, such as `jobs->list()` or `workflow->getHistory()`, use the two timeouts
and the API token. Retries and logging do not apply to them.

The Symfony bundle and the Laravel provider register a client for you; set the same timeout, retry and logging options
under `dapr.client` in their configuration ([Symfony](hosting.md#symfony), [Laravel](hosting.md#laravel)).

## Waiting for and stopping the sidecar

A job or worker starting alongside its sidecar can wait until the sidecar is ready, and shut it down on exit so it does
not outlive the process:

```php
$client->sidecar->awaitSidecarStarted(retryIntervalMs: 500, maxRetries: 20); // throws SidecarUnavailable

register_shutdown_function($client->sidecar->createShutdownHandler());
```

## Error handling

A failed call to the sidecar throws a `DaprException`, and every exception the SDK defines implements
`Dapr\Exceptions\DaprThrowable`. Two kinds of failure are PHP's own exceptions instead: an argument that breaks a
method's contract (`\InvalidArgumentException`, for example an unknown `as` type or mixed conversation inputs), and a
value that cannot be encoded (`\JsonException`). A JSON answer from the sidecar that cannot be decoded, or that has the
wrong shape, is a `MalformedResponse`.

| Exception | Meaning | What to do |
| --- | --- | --- |
| `DaprException` | The sidecar returned an error status or an unfollowed redirect (3xx). `getStatusCode()` returns the HTTP status, `getDaprErrorCode()` returns the sidecar's `errorCode` (such as `ERR_STATE_STORE_NOT_FOUND`), and `getResponseBody()` returns the raw error body including any building-block details. | Check configuration, retry, or report. |
| `ConnectionFailed` (a `SidecarUnavailable`) | No connection was established and no bytes were sent on any attempt. Determined from cURL's sent-byte counter, so non-cURL clients and streamed calls report a plain `SidecarUnavailable`. | Retry, or wait with `awaitSidecarStarted()`. |
| `SidecarUnavailable` (a `DaprException`) | No response arrived: the connection dropped or timed out. Unless it is a `ConnectionFailed`, a write or publish may have succeeded. | Retry only if idempotent; do not compensate as if it definitely failed. |
| `GrpcException` (a `DaprException`) | The sidecar rejected a gRPC call. Only operations without an HTTP API use gRPC, such as [workflow workers](workflows.md) and `jobs->list()`. `status` holds the gRPC status. | Inspect the message, and check `DAPR_API_TOKEN` for `UNAUTHENTICATED`. |
| `SaveStateFailure`, `DeleteStateFailure`, `StaleObjectEtags` (all `DaprException`) | A state write was rejected, for example due to an ETag conflict. | Reload the state and retry. |
| `ConfigurationStreamUnsupported` (a `DaprException`) | Deprecated `configuration->subscribe()` received Dapr 1.19's finite registration instead of an SSE stream. `cleanedUp` indicates whether the sidecar confirmed unsubscription; otherwise `subscriptionId` (when known) gives the ID to unsubscribe. | Switch to `register()` with a mounted `ConfigurationReceiver`. |
| `EtagConflict` (a `DaprException`) | A state write was rejected because the stored ETag no longer matched the one sent. | Reload the item and retry, or abort. |
| `MalformedResponse` (a `DaprException`) | The sidecar returned a 2xx response whose body does not match the documented schema (for example, a JSON string where an object is expected, a wrong field type, or an invalid timestamp). `getStatusCode()` and `getResponseBody()` expose the raw response. | Check SDK, sidecar, and component versions. |
| `WaitTimedOut` | `waitForWorkflowStart()` or `waitForWorkflowCompletion()` ran past its timeout. The workflow may still reach the status later. | Wait again with a longer timeout, or query the status. |
| `HttpException` and its subclasses `MalformedRequest`, `MalformedPayload` (from `dataAs()`), `NotFound`, `Unauthorized`, `ActorBusy` | Raised while serving an incoming sidecar callback or an actor call: the request was malformed, named something unknown, was unauthorized, or hit an actor that is being activated or is ending a turn (`ActorBusy`). | Fix the request or the app configuration. `ActorBusy` is worth retrying. |
| `CacheFailure` | The file-based actor cache could not read, write or remove its files, or met a symlink. The actor's own state is intact. | Fix the permissions or disk, then retry. |
| `KeyNotFound` | A requested actor state key holds no value. | Treat as absent. |
| `IllegalStateTransition` | Your code used an object out of order, such as committing a transaction twice. | Fix the calling code. |
| `ObjectCreationFailed` | An actor, state or handler could not be built from its dependencies. | Register the missing service. |

```php
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;

try {
    $client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
} catch (SidecarUnavailable $e) {
    // the sidecar is not reachable: retry later
} catch (DaprException $e) {
    $logger->error('Dapr rejected the call', ['status' => $e->getStatusCode(), 'code' => $e->getDaprErrorCode()]);
}
```

The `SidecarUnavailable` message and its previous exception can contain transport details, including request URIs.

## Asynchronous calls

The HTTP client has no `...Async` methods: every operation is one blocking-looking method, and you run several at the
same time with [`Concurrent::all()`](concurrency.md).

Three kinds of call are loops or streams rather than one request, and the scheduler cannot split them into pollable
requests:

- `workflow->waitForWorkflowStart()`, `waitForWorkflowCompletion()` and `sidecar->awaitSidecarStarted()` poll. Inside a
  group they pause with `Concurrent::delay()`, so they do not hold up the other tasks and a cancellation ends them.
- `crypto->encryptStream()`, `decryptStream()`, `binaryStore->getStream()` and a PSR-7 body of `invoke` work inside a
  group but block it, see [Concurrency](concurrency.md#what-still-blocks).
- The deprecated `configuration->subscribe()` reads a stream with blocking I/O until it ends or the callback stops it.
  Inside a group it holds up every task and a cancellation cannot interrupt it, so run it in a worker process. Use
  `configuration->register()` instead.

## Concurrency

`Dapr\Concurrency\Concurrent::all()` runs closures concurrently on a single thread: a client method called inside one
suspends its closure (a PHP Fiber) instead of blocking, so the others make progress.

```php
[$user, $cart] = \Dapr\Concurrency\Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
);
```

[Concurrency](concurrency.md) is the guide for the full behavior: results and nesting, `Concurrent::delay()`,
cancellation with `TaskCancelled`, the calls that still block the group, `Concurrent::capture()` / `Context::run()`, and
driving the scheduler from a host event loop with `Scheduler::pump()` and `Scheduler::setWaiter()`.

## Serialization and typed responses

Values you send are encoded as JSON. Values you read come back as decoded JSON (`array`), unless you name a type:
`get(..., as: Order::class)`, `getActorState(..., as: Order::class)`, the declared type of a state or
actor-state property, or an actor interface's return type. The SDK then builds that type:

```php
final readonly class Order
{
    public function __construct(
        public string $id,
        public Money $total,                    // nested classes are built the same way
        public OrderStatus $status,             // a backed enum, from its value
        public \DateTimeImmutable $placedAt,    // from an ISO-8601 string
        public array $lines = [],               // decoded JSON, left as it is
    ) {}
}

$client->state->save('statestore', new \Dapr\State\StateItem('order-1', $order)); // public properties, as JSON
$order = $client->state->get('statestore', 'order-1', as: Order::class)->value;
$total = $client->invoke->invoke('billing', 'total', ['id' => 'order-1'], as: Money::class);
```

`as` takes a class name or a raw type (`array`, the default for state; `mixed`; `string`; `int`; `float`; `bool`).
A missing key gives `null` whatever the type.

- A class with a static `fromArray()` method constructs itself. Other classes are populated via their constructor
  parameters and remaining public properties, recursively. Implement `JsonSerializable` to customize serialization.
- Scalar coercion follows PHP rules: `"2"` fills an `int` with `2` and `7` fills a `string` with `"7"`. Fractional values
  for `int` properties are rejected. Enforce stricter validation in the constructor or `fromArray()` by throwing
  `\InvalidArgumentException`.
- Properties declared `array` receive decoded JSON as is; hydrate their elements manually.
- `DateTimeInterface` values serialize as ISO-8601 strings with microseconds; `DateInterval` preserves sign and
  fractional seconds.
- Date strings hydrate into the declared date class if its constructor accepts a string; `DateTimeInterface` targets
  default to `DateTimeImmutable`.
- Backed enums serialize as their backing value and hydrate from a matching string or integer. Nullable enum fields also
  accept `null`. Union-typed fields with multiple non-null types receive the decoded value.
- An `as` type that names neither an existing class nor a raw type (`array`, `mixed`, `string`, `int`, `float`, `bool`,
  `object`, `null`) throws `\InvalidArgumentException`; cyclic values or nesting deeper than 128 levels throw
  `\JsonException`.

## Testing code that uses the client

`Dapr\Testing\FakeSidecar` is an in-memory sidecar. `client()` returns a real `DaprClient` on top of it, so a test
needs no network and no running Dapr:

```php
use Dapr\Testing\FakeSidecar;

$sidecar = new FakeSidecar();
$checkout = new Checkout($sidecar->client()); // your class, which takes a DaprClient

$checkout->placeOrder('book');

self::assertSame('book', $sidecar->client()->state->get('statestore', 'order-1')->value['item']);
self::assertSame(['id' => 'order-1'], $sidecar->published('orders')[0]->data);
```

| API | Behavior |
| --- | --- |
| State: get, bulk get, save, delete, transaction | Stores values per state store. Stale ETags fail with the same status Dapr returns, so `EtagConflict` can be tested. TTLs and queries are not simulated. |
| Publish, bulk publish | Records a `PublishedEvent` accessible via `published()`. Events are not delivered to subscribers. |
| Operations over gRPC, such as `jobs->list()` | Return the fields configured via `respondToRpc()`. The fake checks them against Dapr's message definition and records each call in `$rpcs`. |
| Everything else | Returns the response configured via `respond()` or `respondToInvoke()`. Unstubbed calls throw a `LogicException` naming the missing route. |

```php
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\RecordedRequest;
use GuzzleHttp\Psr7\Response;

$sidecar
    ->respondToInvoke('billing', 'total', ['amount' => 5])                             // sent as JSON
    ->respondToInvoke('billing', 'refund', new Response(422, [], 'already refunded'))  // fails with a DaprException
    ->respondToInvoke('billing', 'echo', fn(RecordedRequest $request) => $request->json())
    ->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x'])                    // any API, by path
    ->respond('POST', '/v1.0/publish/pubsub/orders', new SidecarUnavailable('down'));  // also instead of the simulation
```

`respondOnce()` stubs only the next call, so a retry can be tested:

```php
$sidecar->respondOnce('POST', '/v1.0/state/statestore', new Response(409)); // the next save throws EtagConflict
$sidecar->respondToRpc('dapr.proto.runtime.v1.Dapr/ListJobs', ['jobs' => [['name' => 'nightly']]]); // jobs->list()
```

`$sidecar->requests` lists every call with its method, path, query, headers and body.

Callback handlers are plain objects: call them with an event, or build the `DaprAppHandler` and pass it a PSR-7 request
to test the routes as well.

```php
$event = \Dapr\PubSub\CloudEvent::fromArray([
    'specversion' => '1.0', 'id' => '1', 'source' => 'test', 'type' => 'order', 'data' => ['id' => 'order-1'],
]);
$status = $orderHandler->handle(new \Dapr\AppCallback\TopicEvent('pubsub', 'orders', $event));
```

For anything else, implement `Dapr\Client\Transport\SidecarTransport` and pass it to `DaprClient::create(transport: ...)`.

## API stability

The public API follows semantic versioning. Classes, methods and namespaces marked `@internal`, including every
`Internal` namespace, may change in any release.
