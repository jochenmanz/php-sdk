# Creating a Dapr Client

```php
$client = \Dapr\Client\DaprClient::create();

$client->state->save(storeName: 'statestore', key: 'greeting', value: 'hello');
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
| Retries | none | `retries: 3`: retries GET, PUT, DELETE, HEAD and OPTIONS calls with seekable bodies that got no response or a `503`, with exponential backoff. Service invocation, actor calls, output bindings, configuration registration and configuration unsubscribe are excluded. |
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
| `KeyNotFound` | A requested actor state key holds no value. | Treat as absent. |
| `IllegalStateTransition` | Your code used an object out of order, such as committing a transaction twice. | Fix the calling code. |
| `ObjectCreationFailed` | An actor, state or handler could not be built from its dependencies. | Register the missing service. |

```php
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;

try {
    $client->state->save(storeName: 'statestore', key: 'greeting', value: 'hello');
} catch (SidecarUnavailable $e) {
    // the sidecar is not reachable: retry later
} catch (DaprException $e) {
    $logger->error('Dapr rejected the call', ['status' => $e->getStatusCode(), 'code' => $e->getDaprErrorCode()]);
}
```

The `SidecarUnavailable` message and its previous exception can contain transport details, including request URIs.

## Asynchronous calls

Every call that is one request to the sidecar has an `...Async` twin that returns a Guzzle promise. It resolves to
what the blocking method returns, and rejects with the same exceptions. Three kinds of method are blocking only,
because they are loops or streams and not one request: `workflow->waitForWorkflowStart()` and
`waitForWorkflowCompletion()` (they poll), `crypto->encryptStream()` and `decryptStream()`, and
`sidecar->awaitSidecarStarted()`. The deprecated `configuration->subscribeAsync()` resolves when its stream opens,
and you call `process()` on it to read events, whereas the blocking `subscribe()` reads them until the stream stops;
use `registerAsync()` instead. The promises are typed (`PromiseInterface<StateQueryResponse>`), so
static analysis and IDEs see the result. Start several calls, then wait for all of them:

```php
use GuzzleHttp\Promise\Utils;

$results = Utils::all([
    'user' => $client->state->getAsync(storeName: 'statestore', key: 'user'),
    'cart' => $client->state->getAsync(storeName: 'statestore', key: 'cart'),
    'flags' => $client->configuration->getAsync(storeName: 'config', keys: ['beta']),
])->wait(); // ['user' => ..., 'cart' => ..., 'flags' => ...]; throws the first DaprException
```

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

$client->state->save(storeName: 'statestore', key: 'order-1', value: $order);          // public properties, as JSON
$order = $client->state->get(storeName: 'statestore', key: 'order-1', as: Order::class);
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

## Coming from the JavaScript SDK

The building blocks have the same names and do the same things; calls are blocking, with an `...Async` twin.

| JavaScript (`@dapr/dapr`) | PHP |
| --- | --- |
| `new DaprClient({ daprHost, daprPort })` | `DaprClient::create()` (reads `DAPR_HTTP_ENDPOINT`/`DAPR_HTTP_PORT`) |
| `client.state.save / get / delete / getBulk / deleteBulk / transaction / query` | `$client->state->save / get / delete / getBulk / deleteBulk / transaction / query` |
| `client.pubsub.publish / publishBulk` | `$client->pubsub->publish / publishBulk` |
| `client.invoker.invoke(appId, method, verb, body)` | `$client->invoke->invoke($appId, $method, $body, $verb)` |
| `client.binding.send` | `$client->binding->send` |
| `client.secret.get / getBulk` | `$client->secret->get / getBulk` |
| `client.configuration.get` | `$client->configuration->get` |
| `client.configuration.subscribe / subscribeWithKeys / subscribeWithMetadata`, `stream.stop()` | `$client->configuration->register($store, $keys, $metadata)` returns a `ConfigurationSubscription`; `unsubscribe($store, $id)` ends it. Changes arrive at a mounted `Dapr\AppCallback\ConfigurationReceiver` ([guide](hosting.md#configuration-updates)), not a stream; `subscribe()` is deprecated |
| `client.lock.lock / unlock` | `$client->lock->lock / unlock` |
| `client.crypto.encrypt / decrypt` | `$client->crypto->encrypt / decrypt` |
| `client.jobs.schedule / get / delete` | `$client->jobs->schedule / get / delete` |
| `client.health.isHealthy`, `client.sidecar.shutdown` | `$client->sidecar->isHealthy / shutdown` |
| `client.conversation.converse` | `$client->conversation->converse` with `ConversationMessage::user(...)` |
| Binary store operations | `$client->binaryStore->set / get / getStream / delete` ([guide](building-blocks.md#binary-store)) |
| Search operations | `$client->search->createIndex / getIndex / listIndexes / deleteIndex / indexDocuments / getDocuments / deleteDocuments / search` |
| Vector operations | `$client->vector->createCollection / getCollection / listCollections / deleteCollection / upsertVectors / getVectors / deleteVectors / queryVectors / batchQueryVectors` |
| Workflow history / listing / rerun | `Dapr\Workflow\WorkflowClient::getWorkflowHistory / listWorkflowInstances / rerunWorkflow` |
| `client.pubsub.subscribeStream` | `Dapr\PubSub\StreamingSubscription` ([guide](pubsub.md#streaming-without-an-http-server)) |
| `DaprWorkflowClient.scheduleNewWorkflow / getWorkflowState / waitForWorkflowStart / waitForWorkflowCompletion / raiseEvent / terminateWorkflow / suspendWorkflow / resumeWorkflow / purgeWorkflow` | the same names on `$client->workflow` |
| `client.workflow.start / get / raise / terminate / pause / resume / purge` (the `DaprClient` surface) | `$client->workflow->scheduleNewWorkflow / getWorkflowState / raiseEvent / terminateWorkflow / suspendWorkflow / resumeWorkflow / purgeWorkflow` |
| `new WorkflowRuntime().registerWorkflow(...).registerActivity(...).start()` | the same on `Dapr\Workflow\Runtime\WorkflowRuntime`; workflows are generators that `yield` tasks |
| `new ActorProxyBuilder(ICounter, client).build(new ActorId(id))` | `new ActorProxy($client->actor)->get(ICounter::class, $id)` |
| `new DaprServer()`, `server.pubsub.subscribe`, `server.binding.receive`, `server.invoker.listen`, `server.actor.registerActor` | `new DaprAppBuilder()->topic(...)->binding(...)->invocation(...)->actors([...])->build()`, served by your PHP host, Symfony or Laravel |

Callback subscriptions such as `server.pubsub.subscribeWithOptions` map to `DaprAppBuilder::topic()`. The Dapr 1.19
streaming subscription RPC supports individual events, metadata and dead letters; use callback subscriptions when
you need bulk delivery or routing rules. See the [support matrix](../readme.md#what-is-supported) for protocol notes.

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
self::assertSame('hello', $client->state->get(storeName: 'statestore', key: 'greeting'));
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
