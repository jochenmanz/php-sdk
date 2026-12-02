# Creating a Dapr Client

```php
$client = \Dapr\Client\DaprClient::create();

$client->state->save(storeName: 'statestore', key: 'greeting', value: 'hello');
$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: ['id' => 1]);
```

The client groups its calls by building block: `state`, `actor`, `pubsub`, `secret`, `binding`, `invoke`, `sidecar`,
`workflow`, `configuration`, `lock`, `metadata`, `jobs`, `crypto`, `conversation`, `binaryStore`, `search` and `vector`.

Use [DaprGrpcClient](grpc.md) for the native gRPC protocol, [WorkflowClient](workflows.md#history-listing-and-rerun)
for workflow history/list/rerun, and [StreamingSubscription](pubsub.md#streaming-without-an-http-server) for a pub/sub
worker without an HTTP server. These optional clients reuse the same endpoint/token configuration.

`create()` finds the sidecar the way every Dapr SDK does: `DAPR_HTTP_ENDPOINT` when it is set (such as
`https://dapr.example.com`), otherwise `http://localhost:$DAPR_HTTP_PORT` (default 3500). `Dapr\Client\SidecarConfig`
reads these variables, `DAPR_API_TOKEN` and the gRPC ones for the workflow runtime in one place.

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
| Binary store operations | `$client->binaryStore->set / get / getStream / delete` ([guide](data-apis.md#binary-store)) |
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

Give `DaprClient::create()` a fake transport that answers like the sidecar. Every building block goes through it,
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

## API stability

The public API follows semantic versioning. Classes, methods and namespaces marked `@internal`, including every
`Internal` namespace, may change in any release. Generated code under `Dapr\Workflow\Proto` is internal too.
