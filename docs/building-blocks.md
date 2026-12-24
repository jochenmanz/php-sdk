# Building blocks

What you can do with the [client](client.md), one building block at a time. [Pub/sub](pubsub.md), [actors](actors.md) and
[workflows](workflows.md) have guides of their own.

| I want to... | Section |
| --- | --- |
| Call another app, or serve its calls | [Service invocation](#service-invocation) |
| Store and read data | [State](#state) |
| Read a password or a key | [Secrets](#secrets) |
| Send to, or receive from, an outside system such as a mail server or a queue | [Bindings](#bindings) |
| Read settings and follow their changes | [Configuration](#configuration) |
| Let only one process do something | [Distributed lock](#distributed-lock) |
| Run something later or regularly | [Jobs](#jobs) |
| Encrypt data with a key that the app never sees | [Cryptography](#cryptography) |
| Call a language model | [Conversation](#conversation) |
| Store files, search text or compare vectors | [Alpha data APIs](#alpha-data-apis) |

The first argument of most methods is the name of a component, such as `statestore`: the `metadata.name` in its YAML file.
Dapr's [component reference](https://docs.dapr.io/reference/components-reference/) lists the products behind each building
block and their settings.

## Service invocation

Call a method on another Dapr app. `invoke()` returns the decoded response body; `invokeMethod()` returns the PSR-7
response when you need the status or headers:

```php
$order = $client->invoke->invoke('orders', 'orders/create', ['item' => 'book']); // POST, JSON in and out
$page = $client->invoke->invoke('orders', 'orders', httpMethod: 'GET', query: ['page' => '2']);
$response = $client->invoke->invokeMethod(
    'files.storage', // the app "files" in the namespace "storage"
    'upload',
    \GuzzleHttp\Psr7\Utils::streamFor(fopen('report.csv', 'r')), // a stream is sent as is
    httpMethod: 'PUT',
    contentType: 'text/csv',
);
```

Serve methods for other apps with `DaprAppBuilder::invocation()`, or with `invocations` in the configuration of
[Symfony](hosting.md#symfony) and [Laravel](hosting.md#laravel). The handler returns a value to send as JSON, `null` for an
empty `200`, or a PSR-7 response:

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

| You want to... | Use |
| --- | --- |
| Read and write a value or an object under one key, which is right for most cases | [`$client->state`](#key-value-operations) |
| Change several keys together or not at all | [`transaction()`](#several-keys-all-or-none) |
| Read and write an object whose properties are keys of their own | [`StateManager`](#state-objects-statemanager) |
| Save data and publish an event about it, without losing either | [`outboxEvent()`](#data-and-event-together-outbox) |

### Key-value operations

```php
use Dapr\State\StateItem;

$client->state->save('statestore', new StateItem('order-1', $order)); // any JSON value or object
$item = $client->state->get('statestore', 'order-1', as: Order::class);
$item->value; // the Order, or null when the key does not exist
$client->state->delete('statestore', 'order-1');

$client->state->save('statestore', new StateItem('a', 1), new StateItem('b', 2)); // several items in one call
foreach ($client->state->getBulk('statestore', keys: ['a', 'b']) as $key => $item) {
    // $item->found, $item->value (or $item->valueAs(SomeClass::class)), $item->etag, $item->error
}
```

`delete()` takes several keys and deletes them one by one, in parallel.

#### An object under one key

Values that belong together fit into one object under one key. The store then always has all of its changes or none:

```php
class OrderTotals
{
    public int $placed = 0;
    public array $perCountry = [];
}

$item = $client->state->get('statestore', 'totals', as: OrderTotals::class);
$totals = $item->value ?? new OrderTotals(); // null when the key does not exist yet
$totals->placed += 1;
$totals->perCountry['DE'] = ($totals->perCountry['DE'] ?? 0) + 1;
$client->state->save('statestore', $item->withValue($totals));
```

#### Two writers and one key

`save()` overwrites whatever is there. To notice that somebody else changed the key since you read it, send the **ETag**, the
store's version of the value, back with the write:

```php
use Dapr\Exceptions\EtagConflict;
use Dapr\State\StateItem;

$item = $client->state->get('statestore', 'stock', as: 'int');
try {
    $client->state->save('statestore', $item->withValue($item->value - 1)); // sends the ETag
} catch (EtagConflict) {
    // somebody else changed the key: read it again and retry, or give up
}
$client->state->delete('statestore', $item); // deletes the key only if nobody has changed it since you read it
```

A key that does not exist yet has no ETag: of two processes that create it, the last one wins.

`StateItem` and `get()` also accept a `Dapr\Consistency\Consistency`. It combines how many replicas must have the value
(`Strong...` or `Eventual...`) with what happens to a second writer (`...FirstWrite` rejects it, `...LastWrite` overwrites).
A write with an ETag always uses first-write. Whether the store distinguishes the levels is up to the store.

#### Queries

Stores that support queries, such as MongoDB, find values by their fields. `query()` takes the query as an array in
[Dapr's format](https://docs.dapr.io/developing-applications/building-blocks/state-management/howto-state-query-api/):

```php
$page = $client->state->query('statestore', [
    'filter' => ['AND' => [
        ['EQ' => ['status' => 'open']],
        ['IN' => ['customer.state' => ['CA', 'WA']]],
    ]],
    'sort' => [['key' => 'placedAt', 'order' => 'DESC']],
    'page' => ['limit' => 20],
]);
foreach ($page->results as $result) {
    // $result->key, $result->value (or $result->valueAs(Order::class)), $result->etag, $result->error
}
// 'page' => ['limit' => 20, 'token' => $page->token] reads the next page
```

This is an alpha API of Dapr.

### State objects (`StateManager`)

The `StateManager` stores every public property of an object under a key of its own, so that other code can read a single one:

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

$state = new MyState();
$stateManager->loadObject($state); // fills the public properties from the store
$state->increment();
$stateManager->saveObject($state);
```

A computed property, which has only a `get` hook, is not stored. Pass a prefix to keep several objects of a class: `loadObject($state, prefix: 'user-7:')`,
and the same for `saveObject()`. `saveObject()` sends the ETags that `loadObject()` has read, and throws `EtagConflict` when
another process saved the object in between. Load an object again before you save it a second time, or you get an
`IllegalStateTransition`. Pass `Consistency::StrongLastWrite` or `Consistency::EventualLastWrite` to
`saveObject()` to overwrite in any case. The same value in the attribute does not switch these checks off.

`saveObject()` writes each key on its own. When the store rejects one of them, the others may have been written. If you need all
or none, keep the object [under one key](#an-object-under-one-key) or use a [transaction](#several-keys-all-or-none).

### Several keys, all or none

The store applies all operations of a transaction or none:

```php
use Dapr\Client\StateTransactionRequest;

$client->state->transaction('statestore', [
    StateTransactionRequest::upsert(key: 'order-1', value: $order),
    StateTransactionRequest::delete(key: 'cart-1'),
]);
```

Send the ETags along where another process may write the same keys. If one of them is stale, nothing is written:

```php
use Dapr\Client\StateTransactionRequest;

$berlin = $client->state->get('statestore', 'stock-berlin', as: 'int');
$hamburg = $client->state->get('statestore', 'stock-hamburg', as: 'int');
$client->state->transaction('statestore', [
    StateTransactionRequest::upsert('stock-berlin', $berlin->value - 1, etag: $berlin->etag),
    StateTransactionRequest::upsert('stock-hamburg', $hamburg->value + 1, etag: $hamburg->etag),
]);
```

On Redis, a stale ETag in a transaction arrives as a plain `DaprException` with status 500, not as `EtagConflict`.

### Data and event together (outbox)

Saving an order and publishing `order placed` are two calls, and a crash in between loses the event. With Dapr's
[outbox](https://docs.dapr.io/developing-applications/building-blocks/state-management/howto-outbox/) the store publishes the
event itself, once the transaction is written:

```yaml
# metadata of the state store component
- name: outboxPublishPubsub
  value: pubsub
- name: outboxPublishTopic
  value: orders
```

```php
use Dapr\Client\StateTransactionRequest;

$client->state->transaction('statestore', [
    StateTransactionRequest::upsert(key: 'order-1', value: $order),
    StateTransactionRequest::outboxEvent(key: 'order-1', data: ['id' => 'order-1', 'status' => 'placed']),
]);
```

The first operation is stored, the second one is published. Subscribe to the topic [as usual](pubsub.md#subscribing).

- Every upsert in a `transaction()` with such a store publishes an event. Give each one its `outboxEvent()`: without it, the event
  holds the whole stored value, in a text form that is not JSON.
- `save()`, `saveObject()` and deletes publish nothing.
- Do not combine the outbox with Dapr's [state encryption](https://docs.dapr.io/developing-applications/building-blocks/state-management/howto-encrypt-state/):
  the events would be encrypted too.
- Use a real broker, also for development. With `pubsub.in-memory`, a transaction with two events blocks.
- Without the two settings, Dapr publishes nothing and reports no error. So check once that your events arrive.

## Secrets

```php
$password = $client->secret->get(storeName: 'vault', key: 'db')['password'] ?? null;
$all = $client->secret->getBulk(storeName: 'vault'); // every secret that the app may read
```

A secret is an array, because some stores keep several values under one name. In a store with single values, such as a local
file, the only key is the name of the secret: `get('file-secrets', 'api-key')['api-key']`.

## Bindings

An output binding sends to an outside system:

```php
$response = $client->binding->send('email', 'create', data: 'hello', metadata: ['to' => 'ada@example.com']);
$response->data; // what the component answered, decoded
```

The operation, here `create`, and the metadata depend on the
[component](https://docs.dapr.io/reference/components-reference/supported-bindings/). An input binding works the other way
round: the sidecar calls your handler when something happens outside, see [Handlers](hosting.md#handlers).

## Configuration

```php
$items = $client->configuration->get(storeName: 'config', keys: ['beta']);
$beta = $items['beta']->value ?? 'off'; // a key that does not exist is missing from the array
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
and needs no PHP extension. For how to run it in production, see [Workers](deployment.md#workers).

- **Missed changes:** Dapr does not report every change, for example while the worker reconnects or after the component was
  reloaded. The worker therefore compares the store with the values your callback has applied, right after connecting and then
  every 60 seconds (`compareEvery: 60.0`), and passes on the differences. A missed change arrives that much later.
- **Failures:** an exception in the callback is logged, and the next comparison repeats the update.
- **Values:** Dapr's message only tells which key has changed. The worker then reads the key from the store, so the callback
  always gets the current value and may skip one that was replaced right away.
- **Deletions:** `$update->deletedKeys` names them. The Azure store does not report deletions, so they arrive with the next
  comparison.
- **Postgres:** pass the channel of your trigger as `metadata: ['pgNotifyChannel' => 'config']`.

An app with a web server can receive changes as [callbacks](hosting.md#configuration-updates) instead.

## Distributed lock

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

`lock()` returns `false` when somebody else holds the lock. The owner is a name that you choose; it must be different in every
process. A lock cannot be extended, and it ends after `expiryInSeconds` even while you work, so choose a time that is long
enough. If the answer to `lock()` is lost, the lock may be held until then. This is an alpha API of Dapr.

[`DaprLockStore`](hosting.md#symfony-integrations) connects Symfony Lock to it.

## Jobs

Dapr stores a job and calls your [job handler](hosting.md#handlers) with the same name when it is due:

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

`schedule` accepts `@daily`, `@every 5m` or a cron expression with seconds, `0 30 2 * * *`. Scheduling a name that exists
fails unless you pass `overwrite: true`. `list()` and `deleteByPrefix()` use the gRPC port of the sidecar.

## Cryptography

```php
$sealed = $client->crypto->encrypt(storeName: 'vault', keyName: 'app-key', data: 'secret', keyWrapAlgorithm: 'RSA');
$plain = $client->crypto->decrypt(storeName: 'vault', keyName: 'app-key', data: $sealed);
```

The key stays in the component. For large data use `encryptStream()` and `decryptStream()`. This is an alpha API of Dapr.

## Conversation

Call a language model through a component, so that the provider is a matter of configuration:

```php
use Dapr\Client\Conversation\ConversationMessage;

$reply = $client->conversation->converse('openai', [
    ConversationMessage::system('Answer in one sentence.'),
    ConversationMessage::user('What is Dapr?'),
]);
echo $reply->text();
```

Two arguments shape the answer. What they do depends on the component:

- `maxTokens: 200` limits its length. `$reply->choices[0]->finishReason` tells whether it was cut off: `length` with OpenAI,
  `max_tokens` with Anthropic.
- `responseFormat: $jsonSchema` makes the model answer with JSON of that form. Give every level of the schema a `type`, or Dapr
  ignores the whole schema. With Anthropic, do not combine it with `tools`, which would then never be called.

`$reply->raw['outputs'][0]['usage'] ?? null` holds the number of tokens as strings, if the component reports them.

To let the model use your code, describe functions with `tools`. The model does not run them: it answers with the calls it
wants, and you send back the results. Limit the rounds, because each one costs money:

```php
use Dapr\Client\Conversation\ConversationMessage;

$tools = [['function' => [
    'name' => 'weather',
    'description' => 'Current weather in a city',
    'parameters' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string']], 'required' => ['city']],
]]];
$messages = [ConversationMessage::user('Do I need an umbrella in Berlin?')];
$reply = $client->conversation->converse('openai', $messages, tools: $tools);

for ($round = 0; $round < 5 && $reply->toolCalls() !== []; $round++) {
    $messages[] = ConversationMessage::assistant($reply->text() ?? '', toolCalls: $reply->toolCalls());
    foreach ($reply->toolCalls() as $call) {
        $arguments = json_decode($call['function']['arguments'] ?? '{}', true); // written by the model: check them
        $result = $weather->in($arguments['city'] ?? '');
        $messages[] = ConversationMessage::tool($call['id'] ?? '', $call['function']['name'], $result);
    }
    $reply = $client->conversation->converse('openai', $messages, tools: $tools);
}
echo $reply->text() ?? 'No answer'; // it may still ask for tools after the last round
```

This is an alpha API of Dapr.

## Alpha data APIs

Dapr 1.19 added these three APIs. What a component can do and which options a query takes depends on the provider, and the
APIs may change with a new Dapr version.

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

`set()` accepts a string or a PSR-7 stream, and rejects a name that exists unless you pass `overwrite: true`. `get()` reads the
whole object into memory; use `getStream()` for large ones and close the stream. The client's timeout also covers the time you
take to read the stream.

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

There are also `getIndex()`, `listIndexes()`, `deleteIndex()`, `getDocuments()` and `deleteDocuments()`. The content of a
`SearchDocument` is a string of bytes; do not encode it yourself. Options that only your provider knows go into the request
array. Before you filter by a field, configure it as filterable in the component or index.

A write may succeed for some documents only: check `$write->failedItems`. `$write->ack` tells whether the documents are
indexed already or queued. Very large counts arrive as strings.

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

There are also `getCollection()`, `listCollections()`, `deleteCollection()`, `getVectors()`, `deleteVectors()` and
`batchQueryVectors()`. A query takes a vector, or `byId` for records similar to an existing one. The SDK does not compute
embeddings: supply vectors with the dimensions of the collection. As with search, check the result for records that failed.
