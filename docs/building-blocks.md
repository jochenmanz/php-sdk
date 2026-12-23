# Building blocks

Three building blocks have their own guides: [Workflows](workflows.md), [Actors](actors.md) and
[Pub/Sub](pubsub.md). This page covers the others.

Every operation below is available on `DaprClient` (see [Creating a Dapr Client](client.md#creating-a-dapr-client))
as a single synchronous-looking method with no `...Async` twin. Run multiple calls concurrently with
[`Concurrent::all()`](concurrency.md). Calls that pass a stream to or from your code (`binaryStore->getStream()`,
`crypto->encryptStream()`, `crypto->decryptStream()`, or a stream body passed to `binaryStore->set()` or `invoke`)
block the entire group while running; see [Concurrency](concurrency.md#what-still-blocks).

## Service invocation

Call a method on another Dapr app. `invoke()` returns the decoded response body; `invokeMethod()` returns the PSR-7
response when you need the status or headers:

```php
$order = $client->invoke->invoke('orders', 'orders/create', ['item' => 'book']); // POST, JSON in and out
$page = $client->invoke->invoke('orders', 'orders', httpMethod: 'GET', query: ['page' => '2']);
$response = $client->invoke->invokeMethod(
    httpMethod: 'PUT',
    appId: new \Dapr\Client\AppId('files', namespace: 'storage'),
    methodName: 'upload',
    data: \GuzzleHttp\Psr7\Utils::streamFor(fopen('report.csv', 'r')), // a stream is sent as is
    contentType: 'text/csv',
);
```

Serve methods that other apps call with `DaprAppBuilder::invocation()`. The handler returns a value to send as JSON,
`null` for an empty `200`, or its own PSR-7 response:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->invocation('orders/create', static fn(\Dapr\AppCallback\InvocationEvent $call): array => [
        'created' => $call->data['item'], // the JSON body, decoded
    ], httpMethods: ['POST'])
    ->invocation('orders', static fn(\Dapr\AppCallback\InvocationEvent $call): array => [
        'page' => (int) ($call->query['page'] ?? 1),
    ], httpMethods: ['GET'])
    ->invocation('orders/{id}', static fn(\Dapr\AppCallback\InvocationEvent $call): array => [
        'id' => $call->parameters['id'], // the route's placeholders, percent-decoded
    ], httpMethods: ['GET'])
    ->build();
```

## State

| You want to... | Use | On failure |
| --- | --- | --- |
| Read and write keys | `$client->state` (`StateHandler`) | throws `DaprException`; a save or delete the sidecar rejects with `409 Conflict` for a stale ETag throws its subclass `EtagConflict` |
| Map an object's public properties to keys | `StateManager::loadObject()` / `saveObject()` | throws `SaveStateFailure` / `DeleteStateFailure` / `StaleObjectEtags` |
| Change several properties atomically | a `TransactionalState` subclass: `begin()` ... `commit()` | throws; nothing is written before `commit()` |

### Key-value operations

```php
use Dapr\Consistency\Consistency;

use Dapr\Client\DeleteTransactionRequest;
use Dapr\State\StateItem;

$item = $client->state->get('statestore', 'key', as: SomeClass::class); // ->value, ->etag
try {
    $client->state->save('statestore', new StateItem('key', $item->value, etag: $item->etag));
} catch (\Dapr\Exceptions\EtagConflict $conflict) {
    // someone else changed the key since it was read; read it again, or give up
}
$value = $client->state->get('statestore', 'key', as: 'string', consistency: Consistency::StrongFirstWrite)->value;

foreach ($client->state->getBulk('statestore', keys: ['a', 'b']) as $key => $item) {
    // $item->found, $item->value (or $item->valueAs(SomeClass::class)), $item->etag, $item->error
}

$client->state->save('statestore', new StateItem('a', 1), new StateItem('b', 2)); // several items in one call
$client->state->delete('statestore', 'a', new DeleteTransactionRequest(key: '0', etag: $etag));
```

`save()` takes only `StateItem`s, and `get()` returns one, with its value and ETag. HTTP saves and transaction upserts
with a non-empty ETag use `first-write` concurrency at the requested consistency level, even when the caller selects
`last-write`. An empty ETag supplies no match condition. For saves, an explicitly requested `first-write` with an
empty ETag can still be insert-only, as with Redis. Conditional deletes send the ETag for the store to check. A write
the sidecar rejects with `409 Conflict` because an ETag no longer matches throws `EtagConflict`. That is the boundary:
a store may report a stale ETag differently. A Redis transaction upsert with a stale ETag, for example, comes back as
HTTP 500, so `transaction()` throws a plain `DaprException` there. A transaction operation without an ETag sends the
consistency level you ask for, always with `last-write`; whether the level has an effect depends on the store.

`delete()` takes any number of keys and runs the deletes in parallel; use `transaction()` for an atomic batch. A string
is an unconditional key; pass a `DeleteTransactionRequest` to supply an ETag or per-item consistency and metadata.

Stores that support queries, such as MongoDB, find values by their fields. `query()` takes a `StateQuery`, or the query as an
array in Dapr's own format:

```php
use Dapr\Client\SortOrder;
use Dapr\Client\StateQuery;
use Dapr\Client\StateQueryFilter;
use Dapr\Client\StateQueryPagination;
use Dapr\Client\StateQuerySort;

$page = $client->state->query('statestore', new StateQuery(
    filter: StateQueryFilter::allOf(
        StateQueryFilter::equals('status', 'open'),
        StateQueryFilter::in('customer.state', ['CA', 'WA']),
    ),
    sort: [new StateQuerySort('placedAt', SortOrder::Descending)],
    page: new StateQueryPagination(limit: 20),
));
foreach ($page->results as $result) {
    // $result->key, $result->value (or $result->valueAs(Order::class)), $result->etag, $result->error
}
// $page->token, passed to StateQueryPagination, reads the next page
```

### State objects (`StateManager`)

```php
#[\Dapr\State\Attributes\StateStore('statestore', \Dapr\Consistency\Consistency::EventualLastWrite)]
class MyState
{
    // Every public property needs a default: saveObject() reads them all, and an uninitialized typed property throws.
    public string $string_value = '';
    public array $complex_type = []; // arrays hold decoded JSON; hydrate elements yourself
    public int $counter = 0;

    public function increment(int $amount = 1): void
    {
        $this->counter += $amount;
    }
}

$stateManager = new \Dapr\State\StateManager($client->state);

$stateManager->save(storeName: 'statestore', item: new \Dapr\State\StateItem(key: $key, value: $body));
$stateManager->saveObject(new MyState());

$state = new MyState();
$stateManager->loadObject($state); // fills the public properties from the store
$item = $stateManager->get(storeName: 'statestore', key: $key);
$value = $item->value;
```

`saveObject()` uses available ETags from `loadObject()` by default. Pass `Consistency::StrongLastWrite` or
`Consistency::EventualLastWrite` to write the object's public instance properties unconditionally.

### Transactional state

Commit operations directly on the client:

```php
$transaction = [
    \Dapr\Client\StateTransactionRequest::upsert(key: 'key', value: $newValue),
    \Dapr\Client\StateTransactionRequest::delete(key: 'other-key'),
];
$client->state->transaction(storeName: 'statestore', operations: $transaction);
```

Or extend `TransactionalState` to stage changes on a state object:

```php
#[\Dapr\State\Attributes\StateStore('statestore', \Dapr\Consistency\Consistency::StrongFirstWrite)]
class SomeState extends \Dapr\State\TransactionalState
{
    public string $value;

    public function ok(): void
    {
        $this->value = 'ok';
    }
}

$state = new SomeState(new \Dapr\State\StateManager($client->state), $logger); // any PSR-3 logger
$state->begin();
$state->value = 'not-ok';
$state->ok();
$state->commit();
```

Assign a whole value to stage it. As with [actor state](actors.md#state-timers-reminders-and-lifecycle), a change inside
an array or object the state holds is not noticed.

## Secrets

```php
// retrieve a single secret
$secret = $client->secret->get(storeName: 'kubernetes', key: 'test');

// retrieve all secrets
$all = $client->secret->getBulk(storeName: 'kubernetes');
```

## Bindings

Send to an output binding:

```php
use Dapr\Client\BindingRequest;

$response = $client->binding->send(
    new BindingRequest('email', 'create', data: 'hello', metadata: ['to' => 'ada@example.com']),
);
```

Receive input bindings with `DaprAppBuilder::binding()` ([hosting](hosting.md#hosting-the-app-callbacks)).

## Configuration

```php
$items = $client->configuration->get(storeName: 'config', keys: ['beta']); // ['beta' => ConfigurationItem]; [] when absent

$subscription = $client->configuration->register(storeName: 'config', keys: ['beta']); // needs an app channel
// ... keep $subscription->id; when done:
$client->configuration->unsubscribe($subscription->storeName, $subscription->id);
```

To follow changes in a long-running process without a web server, use a `ConfigurationWorker`:

```php
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\Configuration\ConfigurationWorker;

$worker = new ConfigurationWorker('config', static function (ConfigurationUpdate $update) use ($flags): void {
    foreach ($update->items as $key => $item) {
        $flags->set((string) $key, $item->value); // PHP turns a key such as "7" into an integer
    }
    array_map($flags->remove(...), $update->deletedKeys);
}, keys: ['beta']);
$worker->run(); // until SIGTERM or SIGINT, or stop()
```

The callback first receives the current values and then every change. It runs in the worker process, so the values reach only
that process. To follow the configuration inside another worker, run both:
`Concurrent::all($topicWorker->run(...), $worker->run(...))`. The worker uses the gRPC port and the HTTP port of the sidecar
and needs no PHP extension.

- **Missed changes:** Dapr does not report every change, for example while the worker reconnects or after the component was
  reloaded. The worker therefore compares the store with the values your callback has applied, right after connecting and then
  every 60 seconds (`compareEvery: 60.0`), and passes on the differences. A missed change arrives that much later.
- **Failures:** an exception in the callback is logged, and the next comparison repeats the update.
- **Values:** Dapr's message only tells which key has changed. The worker then reads the key from the store, so the callback
  always gets the current value and may skip one that was replaced right away.
- **Deletions:** `$update->deletedKeys` names them. The Azure store does not report deletions, so they arrive with the next
  comparison.
- **Postgres:** pass the channel of your trigger as `metadata: ['pgNotifyChannel' => 'config']`.

An app with a web server can receive changes as callbacks instead. `register()` instructs the sidecar to POST changes for the specified keys (or the entire store when no keys are given)
to the app, returning a `ConfigurationSubscription` with the store name and opaque `id`. The sidecar requires an app
channel (`--app-port`); without one, registration fails with `ERR_APP_CHANNEL_NIL`. Mount a
`Dapr\AppCallback\ConfigurationReceiver` to handle updates ([hosting](hosting.md#configuration-updates)).

- Subscriptions live until `unsubscribe($storeName, $id)` ends them or the sidecar restarts; keep the ID or unsubscribe
  in a `finally` block.
- Neither `register()` nor `unsubscribe()` is retried by the client's `retries` option. When either fails without a
  response (`SidecarUnavailable`), treat the outcome as unknown.
- `unsubscribe()` returns `true` only for an HTTP 2xx response with JSON `{"ok":true}`, `false` for a 2xx without that
  confirmation, and throws a `DaprException` for an error status.

## Distributed lock

Dapr alpha API (`/v1.0-alpha1/lock`):

```php
if ($client->lock->lock(storeName: 'lockstore', resourceId: 'report', lockOwner: 'worker-1', expiryInSeconds: 30)) {
    try {
        // ...
    } finally {
        $status = $client->lock->unlock(storeName: 'lockstore', resourceId: 'report', lockOwner: 'worker-1');
        // UnlockStatus::Success, LockDoesNotExist, LockBelongsToOthers or InternalError
    }
}
```

`lock()` is a POST and is never retried: if the response is lost, the sidecar may hold a lock the caller never saw
confirmed, remaining held until `expiryInSeconds` elapses. Choose an expiry you can afford to wait out.

For Symfony Lock integration (`DaprLockStore`), see [Symfony integrations](hosting.md#symfony-integrations).

## Jobs

Schedule, inspect and delete jobs; the sidecar calls your `DaprAppBuilder::job()` handler when a job fires
([hosting](hosting.md#hosting-the-app-callbacks)):

```php
use Dapr\Client\JobFailurePolicy;

$client->jobs->schedule(
    'nightly-report',
    data: ['format' => 'pdf'],
    schedule: '@daily',
    failurePolicy: JobFailurePolicy::constant(interval: '30s', maxRetries: 3),
);
$client->jobs->schedule('remind-42', data: ['order' => 42], dueTime: '10m', overwrite: true); // once, in ten minutes
$job = $client->jobs->get('nightly-report'); // Job: $job->schedule, $job->data; throws DaprException if there is none
$client->jobs->delete('nightly-report');

foreach ($client->jobs->list() as $job) {
    echo $job->name;
}
$client->jobs->deleteByPrefix('report-');
```

`list()` and `deleteByPrefix()` have no HTTP API in Dapr, so they use the sidecar's gRPC port (`DAPR_GRPC_ENDPOINT`, or
`DAPR_GRPC_PORT` on localhost).

## Cryptography

Dapr alpha API (`/v1.0-alpha1/crypto`). Use `encryptStream()` and `decryptStream()` for large payloads:

```php
$sealed = $client->crypto->encrypt(storeName: 'vault', keyName: 'app-key', data: 'secret', keyWrapAlgorithm: 'RSA');
$plain = $client->crypto->decrypt(storeName: 'vault', keyName: 'app-key', data: $sealed);
```

## Conversation

Dapr alpha API (`/v1.0-alpha2/conversation`) for LLM components:

```php
use Dapr\Client\Conversation\ConversationMessage;

$reply = $client->conversation->converse('openai', [
    ConversationMessage::system('Answer in one sentence.'),
    ConversationMessage::user('What is Dapr?'),
]);
echo $reply->text(); // $reply->toolCalls(), $reply->choices, $reply->raw['usage']
```

## Alpha data APIs

The `binaryStore`, `search` and `vector` handlers target Dapr 1.19 alpha components. Component capabilities and query
options vary by provider, and alpha contracts may change with the runtime.

### Binary store

```php
$client->binaryStore->set('files', 'invoices/123.pdf', $pdfBytes);
$bytes = $client->binaryStore->get('files', 'invoices/123.pdf');
$client->binaryStore->set('files', 'invoices/123.pdf', $replacementStream, overwrite: true);

$stream = $client->binaryStore->getStream('files', 'invoices/123.pdf');
try {
    while (!$stream->eof()) {
        echo $stream->read(8192);
    }
} finally {
    $stream->close();
}
$client->binaryStore->delete('files', 'invoices/123.pdf');
```

`set()` accepts a byte string or PSR stream and rejects an existing filename unless `overwrite: true`. `get()`
materializes the response as a string; use `getStream()` for large objects and close the stream when done. Filenames
(including slashes) are encoded as a single path segment. Streamed responses keep the client's finite timeout.

`getStream()` and a stream passed to `set()` block every task of a `Concurrent::all()` group until the response has
started or the stream has been sent (see [Concurrency](concurrency.md#what-still-blocks)): drain and close the stream before you
start further work in the same group.

### Search

```php
use Dapr\Client\Search\SearchDocument;

$client->search->createIndex('search', 'articles');
$write = $client->search->indexDocuments('search', 'articles', [
    new SearchDocument('one', '{"title":"Dapr workflows"}', ['source' => 'guide']),
], ['mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION', 'waitTimeout' => '10s']);

$results = $client->search->search('search', 'articles', [
    'text' => 'workflows',
    'topK' => 10,
    'includeContent' => true,
]);
foreach ($results->hits as $hit) {
    echo $hit->document->id;
}
```

Also exposes `getIndex`, `listIndexes`, `deleteIndex`, `getDocuments` and `deleteDocuments`. `SearchDocument::content`
holds raw bytes (not base64); the SDK handles HTTP protobuf encoding. Request arrays preserve provider-specific query,
metadata, indexing and continuation options. Configure filterable fields in the component/index before using filters.

Writes may complete immediately or be queued; inspect `ack` and `failedItems` before retrying, since a 200 response can
carry per-document failures. Large 64-bit counts remain strings rather than losing precision.

### Vector search

```php
use Dapr\Client\Vector\VectorRecord;

$client->vector->createCollection('vectors', 'articles', 3, 'DISTANCE_METRIC_COSINE');
$write = $client->vector->upsertVectors('vectors', 'articles', [
    new VectorRecord('one', [0.1, 0.2, 0.3], 'original bytes', ['category' => 'guide']),
], ['mode' => 'INDEXING_MODE_WAIT_FOR_COMPLETION', 'waitTimeout' => '10s']);

$result = $client->vector->queryVectors('vectors', 'articles', [
    'vector' => ['values' => [0.1, 0.2, 0.3]],
    'topK' => 5,
    'includePayload' => true,
]);
foreach ($result->matches as $match) {
    echo $match->record->id;
}
```

Also exposes `getCollection`, `listCollections`, `deleteCollection`, `getVectors`, `deleteVectors` and
`batchQueryVectors`. Queries accept an explicit vector or `byId` (providers may exclude the source record from by-ID
results). The SDK does not compute embeddings; supply vectors matching the collection's dimensions. Payloads are raw
byte strings encoded by the SDK for HTTP transport. Inspect per-record write failures and per-query batch errors before
retrying.
