# Creating a Dapr Client

```php
$client = \Dapr\Client\DaprClient::create();

$client->state->save('statestore', new \Dapr\State\StateItem('greeting', 'hello'));
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
```

The client groups its calls by building block: `state`, `actor`, `pubsub`, `secret`, `binding`, `invoke`, `sidecar`,
`workflow`, `configuration`, `lock`, `metadata`, `jobs`, `crypto`, `conversation`, `binaryStore`, `search` and `vector`.

Use [DaprGrpcClient](#grpc-client) for the native gRPC protocol, [WorkflowClient](workflows.md#history-listing-and-rerun)
for workflow history/list/rerun, and [StreamingSubscription](pubsub.md#streaming-without-an-http-server) for a pub/sub
worker without an HTTP server. These optional clients reuse the same endpoint/token configuration.

`create()` finds the sidecar the way every Dapr SDK does: `DAPR_HTTP_ENDPOINT` when it is set (such as
`https://dapr.example.com`), otherwise `http://localhost:$DAPR_HTTP_PORT` (default 3500). `Dapr\Client\SidecarConfig`
reads these variables, `DAPR_API_TOKEN` and the gRPC ones for the gRPC clients and workflow runtime in one place.

| Setting | Default | Argument of `create()` |
| --- | --- | --- |
| Whole-call timeout | 60 s (the deprecated configuration stream is exempt) | `timeout: 10.0`, or `null` for none |
| Connect timeout | 5 s | `connectTimeout: 2.0` |
| Retries | none | `retries: 3`: retries GET, PUT, DELETE, HEAD and OPTIONS calls with seekable bodies that got no response (connection refused, dropped or timed out before any reply) or a `503`, with exponential backoff. A response that timed out while arriving is not retried: the sidecar already served the call. Service invocation, actor calls, output bindings, configuration registration and configuration unsubscribe are excluded. |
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

The Symfony bundle and the Laravel provider register a client for you; set the same timeout, retry and logging options
under `dapr.client` in their configuration ([Symfony](hosting.md#symfony), [Laravel](hosting.md#laravel)).

## Waiting for and stopping the sidecar

A job or worker that starts next to its sidecar can wait until the sidecar is ready, and ask it to stop when the work
is done, so the sidecar does not outlive the app:

```php
$client->sidecar->awaitSidecarStarted(retryIntervalMs: 500, maxRetries: 20); // throws SidecarUnavailable

register_shutdown_function($client->sidecar->createShutdownHandler());
```

## Error handling

A failed call to the sidecar throws a `DaprException`, and every exception the SDK defines implements
`Dapr\Exceptions\DaprThrowable`. Two kinds of failure are PHP's own exceptions instead: an argument that breaks a
method's contract (`\InvalidArgumentException`, for example an unknown `as` type or mixed conversation inputs), and a
value that cannot be encoded or a JSON response that cannot be decoded (`\JsonException`).

| Exception | Meaning | What to do |
| --- | --- | --- |
| `DaprException` | The sidecar answered with an error status, or with a redirect it did not serve (a 3xx). `getStatusCode()` is the HTTP status, `getDaprErrorCode()` the sidecar's `errorCode`, such as `ERR_STATE_STORE_NOT_FOUND`, and `getResponseBody()` the raw error body with any building-block details. | Check configuration, retry or report. |
| `SidecarUnavailable` (a `DaprException`) | No response arrived: the sidecar is not running, not reachable or timed out. | Retry later, or wait with `awaitSidecarStarted()`. |
| `GrpcException` (a `DaprException`) | A gRPC call failed. Exposes `grpcStatus`, `details` and trailer `metadata`. | Inspect `grpcStatus`, retry or fix credentials/config. |
| `SaveStateFailure`, `DeleteStateFailure`, `StaleObjectEtags` (all `DaprException`) | A state write was rejected, for example by an ETag conflict. | Reload the state and try again. |
| `ConfigurationStreamUnsupported` (a `DaprException`) | The deprecated `configuration->subscribe()` got Dapr 1.19's finite registration instead of a stream. `cleanedUp` says whether the sidecar confirmed that the SDK unsubscribed it; if not, `subscriptionId` (when known) is the ID to unsubscribe. | Move to `register()` and a mounted `ConfigurationReceiver`. |
| `EtagConflict` (a `DaprException`) | A state write was refused because the stored ETag no longer matches the one sent. | Read the item again and retry, or give up. |
| `MalformedResponse` (a `DaprException`) | The sidecar answered successfully, but the body has not the documented shape, such as a JSON string where an object belongs. `getStatusCode()` and `getResponseBody()` show what arrived. | Check the SDK and sidecar versions and the component. |
| `WaitTimedOut` | `waitForWorkflowStart()` or `waitForWorkflowCompletion()` ran past its timeout. The workflow may still reach the status later. | Wait again with a longer timeout, or query the status. |
| `HttpException` and its subclasses `MalformedRequest`, `NotFound`, `Unauthorized`, `ActorBusy` | Raised while serving an incoming sidecar callback or an actor call: the request was malformed, named something unknown, was unauthorized, or hit an actor that is ending a turn (`ActorBusy`). | Fix the request or the app configuration. `ActorBusy` is worth retrying. |
| `CacheFailure` | The file-based actor cache could not read, write or remove its files, or met a symlink. The actor's own state is intact. | Fix the permissions or disk, then retry. |
| `RegistryException` | A workflow or activity could not be registered or found: its name is taken or cannot be derived, the registry is frozen, or the sidecar asked for an unregistered name. | Register it by name before the runtime starts. |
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
same time with [`Concurrent::all()`](concurrency.md). (The gRPC client and the gRPC workflow client keep their typed
`...Async` twins, see below.)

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

`Dapr\Concurrency\Concurrent::all()` runs closures at the same time on one thread: a client method called inside one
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

- A class with a static `fromArray()` builds itself. Other classes are filled through their constructor parameters,
  then their remaining public properties, recursively. Implement `JsonSerializable` to control a class's JSON.
- A property declared `array` receives the decoded JSON as is; hydrate its elements yourself.
- `DateTimeInterface` values travel as ISO-8601 strings with microseconds; `DateInterval` keeps its sign and
  fractions.
- Date strings hydrate to the specified date class when its constructor accepts the string. A
  `DateTimeInterface` target uses `DateTimeImmutable`.
- Backed enums travel as their value and hydrate from a matching string or integer of the enum's backing type.
  Nullable enum fields also accept `null`. Union-typed fields with multiple non-null types receive the decoded value.
- A type that names no class and no raw type (`array`, `mixed`, `string`, `int`, `float`, `bool`, `object`, `null`)
  throws `\InvalidArgumentException`; values nested deeper than 128 levels, or cyclic,
  throw `\JsonException`.

## gRPC client

The gRPC client is separate from the HTTP `DaprClient`, so callers can use Dapr's native message types without
translating them into HTTP requests. It requires `ext-grpc`, `grpc/grpc` and `google/protobuf`; HTTP-only applications
do not need these optional dependencies.

```php
$client = \Dapr\Client\DaprGrpcClient::fromEnvironment(timeout: 30.0); // or DaprClient::grpc(timeout: 30.0)
$client->storeState('statestore', 'greeting', 'hello');
$state = $client->loadState('statestore', 'greeting');
echo $state->getData();
$client->publish('pubsub', 'orders', '{"id":1}', 'application/json');
```

These shortcuts preserve bytes; they do not automatically JSON-encode PHP values. The full unary RPC surface uses
generated request and response classes under `Dapr\Proto\Runtime\V1` and `Dapr\Proto\Common\V1`:

```php
$reply = $client->getState(new \Dapr\Proto\Runtime\V1\GetStateRequest([
    'store_name' => 'statestore',
    'key' => 'greeting',
]));
echo $reply->getData();
```

Every unary method has a typed `...Async` counterpart. Calls start before their promises are waited on; responses
are resolved when `wait()` drives the native gRPC operation. The response type is the same as the blocking method.
Generated RPC names follow Dapr's protocol, including explicit `Alpha1` or `Alpha2` suffixes where applicable. The
bindings include state, invocation, publishing, bindings, secrets, configuration, locks, metadata, jobs, conversation,
search and vector unary operations. Streaming RPCs use the shared connection rather than unary methods.

The endpoint comes from `DAPR_GRPC_ENDPOINT` (HTTPS enables TLS), otherwise localhost on `DAPR_GRPC_PORT` (50001 by
default). `DAPR_API_TOKEN` is attached to RPC metadata. The configured token takes precedence over a token supplied
as per-call metadata. Unary calls default to a 60-second deadline and are never automatically retried. Long-lived
streams have no overall deadline unless the caller supplies one and must be cancelled by their owner.

Failures use `Dapr\Exceptions\GrpcException`, a `DaprException` exposing `grpcStatus`, `details` and trailer `metadata`.
A gRPC status is not an HTTP status. Missing optional dependencies raise an SDK exception explaining what to install.

Workflow history, listing and rerun use the task-hub service through [WorkflowClient](workflows.md#history-listing-and-rerun).
Runtime protobuf sources and facade methods are generated by `scripts/generate-runtime-grpc.py` from pinned Dapr
sources; generated files should not be edited manually.

## Testing code that uses the client

Give `DaprClient::create()` a fake transport that answers like the sidecar. Every HTTP building block goes through it,
so a test needs no HTTP library and no running sidecar:

```php
use Dapr\Client\Transport\SidecarTransport;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;

$sidecar = new class implements SidecarTransport {
    /** @var list<string> */
    public array $calls = [];

    public function request(string $method, string $path, array $options = []): PromiseInterface
    {
        $this->calls[] = "{$method} {$path}";

        return Create::promiseFor(new Response(200, [], '"hello"'));
    }
};

$client = \Dapr\Client\DaprClient::create(transport: $sidecar);
self::assertSame('hello', $client->state->get('statestore', 'greeting')->value);
self::assertSame(['GET /v1.0/state/statestore/greeting'], $sidecar->calls);
```

To fail a call, return `Create::rejectionFor(new DaprException('...', statusCode: 500))`.

For gRPC tests, inject a fake `Dapr\Client\Grpc\RpcInvoker` into `DaprGrpcClient` or `Dapr\Workflow\WorkflowClient`.
The boundary accepts fully qualified RPC paths and typed protobuf messages, so a test can verify the request and
resolve or reject a typed promise without a sidecar or `ext-grpc`.

## API stability

The public API follows semantic versioning. Classes, methods and namespaces marked `@internal`, including every
`Internal` namespace, may change in any release. Generated code under `Dapr\Workflow\Proto` and `Dapr\Proto` is
internal too.
