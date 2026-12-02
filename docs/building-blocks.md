# Building blocks

## Service invocation

Call a method on another Dapr app. `invoke()` returns the decoded response body; `invokeMethod()` returns the PSR-7
response when you need the status or headers:

```php
$order = $client->invoke->invoke('orders', 'orders/create', ['item' => 'book']);          // POST, JSON in and out
$page = $client->invoke->invoke('orders', 'orders', httpMethod: 'GET', query: ['page' => '2']);
$response = $client->invoke->invokeMethod(
    httpMethod: 'PUT',
    appId: new \Dapr\Client\AppId('files', namespace: 'storage'),
    methodName: 'upload',
    data: \GuzzleHttp\Psr7\Utils::streamFor(fopen('report.csv', 'r')),                   // a stream is sent as is
    contentType: 'text/csv',
);
```

Serve methods that other apps call with `DaprAppBuilder::invocation()`. The handler returns a value to send as JSON,
`null` for an empty `200`, or its own PSR-7 response:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->invocation('orders/create', static fn(\Dapr\AppCallback\InvocationEvent $call): array => [
        'created' => $call->data['item'],   // the JSON body, decoded
    ], httpMethods: ['POST'])
    ->invocation('orders', static fn(\Dapr\AppCallback\InvocationEvent $call): array => [
        'page' => (int) ($call->query['page'] ?? 1),
    ], httpMethods: ['GET'])
    ->build();
```

## Other building blocks

```php
use Dapr\Client\BindingRequest;
use Dapr\Client\Conversation\ConversationMessage;
use Dapr\Client\JobFailurePolicy;

// Output bindings
$response = $client->binding->send(new BindingRequest('email', 'create', data: 'hello', metadata: ['to' => 'ada@example.com']));

// Configuration: read, then register for changes, which the sidecar POSTs to the app's mounted ConfigurationReceiver
$items = $client->configuration->get(storeName: 'config', keys: ['beta']);   // ['beta' => ConfigurationItem]; [] when absent
$subscription = $client->configuration->register(storeName: 'config', keys: ['beta']);   // needs an app channel
// ... keep $subscription->id; when done:
$client->configuration->unsubscribe($subscription->storeName, $subscription->id);

// Distributed lock
if ($client->lock->lock(storeName: 'lockstore', resourceId: 'report', lockOwner: 'worker-1', expiryInSeconds: 30)) {
    try { /* ... */ } finally {
        $status = $client->lock->unlock(storeName: 'lockstore', resourceId: 'report', lockOwner: 'worker-1');
        // UnlockStatus::Success, LockDoesNotExist, LockBelongsToOthers or InternalError
    }
}

// Jobs: the sidecar calls the app's DaprAppBuilder::job('nightly-report', ...) handler when due
$client->jobs->schedule('nightly-report', data: ['format' => 'pdf'], schedule: '@daily',
    failurePolicy: JobFailurePolicy::constant(interval: '30s', maxRetries: 3));
$job = $client->jobs->get('nightly-report');   // ?Job: $job->schedule, $job->getData()

// Cryptography
$sealed = $client->crypto->encrypt(storeName: 'vault', keyName: 'app-key', data: 'secret', keyWrapAlgorithm: 'RSA');
$plain = $client->crypto->decrypt(storeName: 'vault', keyName: 'app-key', data: $sealed);

// Conversation (LLM components)
$reply = $client->conversation->converse('openai', [
    ConversationMessage::system('Answer in one sentence.'),
    ConversationMessage::user('What is Dapr?'),
]);
echo $reply->text();            // $reply->toolCalls(), $reply->choices, $reply->raw['usage']
```

## Configuration

`register()` and `registerAsync()` ask the sidecar to POST every change of the given keys (or of the whole store, with
no keys) to the app, and return a `ConfigurationSubscription` with the store name and the sidecar's opaque `id`. The
sidecar needs an app channel (`--app-port`); without one, registration fails with `ERR_APP_CHANNEL_NIL`. Mount a
`Dapr\AppCallback\ConfigurationReceiver` to receive the changes ([hosting](hosting.md#configuration-updates)).

The subscription lasts until `unsubscribe($storeName, $id)` ends it or the sidecar restarts, so keep the ID or
unsubscribe in a `finally` block. One registration covers all its keys; a rejected one creates nothing. Neither call
is retried by the client's `retries` option: a repeated registration could create a second subscription, and a repeated
unsubscribe answers that the subscription does not exist. When either call fails without a response
(`SidecarUnavailable`), treat the outcome as unknown.

`unsubscribe()` returns true only for an HTTP 2xx response with JSON `{"ok":true}`. An unconfirmed
response returns false unless the transport raises an exception.

`subscribe()`, `subscribeAsync()` and `SubscribeConfigurationStream` are deprecated. They read a Server-Sent Events
stream, which Dapr 1.19 does not send over HTTP: it answers with a finite JSON registration. They then unsubscribe that
registration and throw `Dapr\Exceptions\ConfigurationStreamUnsupported`, which names the migration. `cleanedUp` is
true only when the sidecar confirmed the unsubscribe. When it did not, `cleanedUp` is false and `subscriptionId` holds
the ID to unsubscribe later. The previous exception is the failure when the unsubscribe threw, and absent when it got
an answer that does not confirm, such as `{"ok":false}`. `getStatusCode()` and `getResponseBody()` are those of the
registration response in every case. A transport that really streams events keeps working until the next major version removes the stream.

## Accessing Secrets

You can access secrets easily:

```php
<?php

// retrieve a single secret
$client->secret->get(storeName: 'kubernetes', key: 'test');

// retrieve all secrets
$client->secret->getBulk(storeName: 'kubernetes');
```

## Accessing State

| You want to... | Use | On failure |
| --- | --- | --- |
| Read and write keys | `$client->state` (`StateHandler`) | throws `DaprException`; `trySave()`/`tryDelete()` return `false` on an ETag mismatch only |
| Map an object's public properties to keys | `StateManager::loadObject()` / `saveObject()` | throws `SaveStateFailure` / `DeleteStateFailure` |
| Change several properties atomically | a `TransactionalState` subclass: `begin()` ... `commit()` | throws; nothing is written before `commit()` |

### Accessing State Directly

```php
use Dapr\Consistency\Consistency;

$item = $client->state->getWithEtag(storeName: 'statestore', key: 'key', as: SomeClass::class);   // ->value, ->etag
$saved = $client->state->trySave(storeName: 'statestore', key: 'key', value: $item->value, etag: $item->etag ?? '');
// false only when someone else changed the key since it was read; other failures throw
$value = $client->state->get(storeName: 'statestore', key: 'key', as: 'string', consistency: Consistency::StrongFirstWrite);

foreach ($client->state->getBulk(storeName: 'statestore', keys: ['a', 'b']) as $key => $item) {
    // $item->found, $item->value (or $item->getValue(SomeClass::class)), $item->etag, $item->error
}
$client->state->deleteBulk(storeName: 'statestore', keys: [
    'a',
    new \Dapr\Client\DeleteTransactionRequest(key: '0', etag: $etag),
]);
```

HTTP saves and transaction upserts with a non-empty ETag use `first-write` concurrency
at the requested consistency level, even when the caller selects `last-write`.
An empty ETag supplies no match condition. For saves, an explicitly requested
`first-write` with an empty ETag can still be insert-only, as with Redis.
Conditional deletes send the ETag for the store to check.
Pass a list to `deleteBulk()` or `deleteBulkAsync()`. A string is an unconditional key. Use a
`DeleteTransactionRequest` to supply an ETag or per-item consistency and metadata. Per-item settings
override the corresponding batch defaults.

### Abstract via Object

```php
<?php
#[\Dapr\State\Attributes\StateStore('statestore', 'eventual-last-write')] // a Consistency value
class MyState {
    /**
     * @var string 
     */
    public string $string_value;
    
    /**
     * Arrays hold decoded JSON; hydrate their elements yourself.
     */
    public array $complex_type;
    
    /**
      * @var SomeObject 
      */
    public SomeObject $object_type;
    
    /**
     * @var int 
     */
    public int $counter = 0;

    /**
     * Increment the counter
     * @param int $amount Amount to increment by
     */
    public function increment(int $amount = 1): void {
        $this->counter += $amount;
    }
}

$stateManager = new \Dapr\State\StateManager($client->state);

$stateManager->save(storeName: 'statestore', item: new \Dapr\State\StateItem(key: $key, value: $body));
$stateManager->saveObject(new MyState);

$state = new MyState();
$stateManager->loadObject($state); // fills the public properties from the store
$item = $stateManager->get(storeName: 'statestore', key: $key);
$value = $item->value;
```

`saveObject()` uses available ETags from `loadObject()` by default. Pass `Consistency::StrongLastWrite`
or `Consistency::EventualLastWrite` to write the object's public instance properties unconditionally.

### Transactional State

You can also use transactional state to interact with state objects by extending `TransactionalState` with our state
objects or commit transactions directly.

#### Directly with the client

```php
$transaction = [
    \Dapr\Client\StateTransactionRequest::upsert(key: 'key', value: $newValue),
    \Dapr\Client\StateTransactionRequest::delete(key: 'other-key'),
];
$client->state->transaction(storeName: 'statestore', operations: $transaction);
```

#### Abstracted via an Object

```php
#[\Dapr\State\Attributes\StateStore('statestore', 'strong-first-write')]
class SomeState extends \Dapr\State\TransactionalState {
    public string $value;
    public function ok(): void {
        $this->value = 'ok';
    }
}

$state = new SomeState(new \Dapr\State\StateManager($client->state), $logger); // any PSR-3 logger
$state->begin();
$state->value = 'not-ok';
$state->ok();
$state->commit();
```

## Symfony distributed locks

Pass a `Dapr\Bridge\Symfony\Lock\DaprLockStore` to Symfony's `LockFactory` to use a Dapr lock component.
The store requests a fixed lease of 300 seconds by default. Set the constructor's `leaseSeconds` argument
to a positive integer to change the lease. If a holder exits without releasing the lock, other owners
may have to wait for the full lease.

The store measures the local lease deadline before sending the acquisition request. Symfony's TTL
and calls to `refresh()` cap the local key lifetime at the time remaining on that lease. Refresh makes
no renewal request to Dapr. After the lease expires, Symfony reports an expired lock on refresh.
Explicit release and Symfony's automatic release use the original acquisition token. Releasing a key
that the store never acquired is a no-op. If Dapr does not confirm release, the store stops reporting
ownership and rejects acquisition and refresh on that key. Call `release()` again to resolve the
uncertainty using the original token.

Symfony's stock `CombinedStore` catches member release exceptions and reports them through its
logger when configured. The outer `release()` can return normally even if a Dapr member still holds
its lease. Symfony checks whether the combined store reports ownership after deleting, and an
unconfirmed release cannot establish ownership. If callers need observable release failures, use
`DaprLockStore` directly with `LockFactory`. For a composed lock, configure the `CombinedStore`
logger and retain the lock or its `Key` for explicit retries. A retry with the same key uses the
original token for any unconfirmed release. Symfony's destructor does not retry it after the
outer release returns.

To release a serialized Symfony key, reconstruct the store with the same component name, owner
prefix and `storeIdentity`, pointing at the same backend. The default identity is shared by stores
with the same component name and owner prefix. Give distinct `CombinedStore` members with
otherwise identical settings distinct, stable `storeIdentity` values, for example when two sidecars
expose different Redis backends under the same component name. Use only one member per backend
and component so each quorum vote represents an independent lock. Legacy serialized keys carry
a single unlock token with no store identity. Release them through the original backend and
component directly.
