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

// Configuration: read, then stream changes until the callback stops (which also unsubscribes)
$items = $client->configuration->get(storeName: 'config', keys: ['beta']);   // ['beta' => ConfigurationItem]
$client->configuration->subscribe('config', static function ($event, $stream): void {
    foreach ($event->items as $key => $item) { /* $item->value, $item->version */ }
    $stream->stop();
}, keys: ['beta']);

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
$client->state->deleteBulk(storeName: 'statestore', keys: ['a', 'b']);   // or ['a' => $etagA, ...]
```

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
