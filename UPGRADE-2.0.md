# Upgrading from `dapr/php-sdk` 1.x to `jochenmanz/dapr-php-sdk` 2.0

`jochenmanz/dapr-php-sdk` 2.0 continues `dapr/php-sdk` 1.2. The `Dapr\` namespace and most building-block APIs are
the same, but 2.0 is a library, not an app framework: the `App` class, its php-di container and its router are gone.
The SDK now answers the sidecar's callbacks through a PSR-15 handler that you mount in plain PHP, Symfony or Laravel.

This guide lists every change a 1.x application has to make, in the order you will hit them. Features that are new in
2.0, such as workflows and the framework bridges, are in the [changelog](CHANGELOG.md) and the [readme](readme.md).

## 1. Requirements

| | 1.x | 2.0 |
| --- | --- | --- |
| PHP | 8.4 | 8.5 |
| Dapr runtime | 1.x | 1.19 (tested in CI) |
| Guzzle | 7 | 8 (`guzzlehttp/psr7` 3) |
| Required packages | php-di, php-di/invoker, nikic/fast-route, nyholm/psr7, nyholm/psr7-server, laminas-httphandlerrunner, monolog, nette/php-generator | Guzzle and PSR interfaces only |

Everything else is optional and only needed for the feature that uses it (see `suggest` in `composer.json`):
`ext-grpc`, `grpc/grpc` and `google/protobuf` for workflows, `php-di/php-di` for `Dapr\Bridge\PhpDi`, and the Symfony
or Laravel components for their bridges. If your own code used Monolog or php-di through the SDK, require them
directly.

## 2. Switch the package

```bash
composer remove dapr/php-sdk
composer require jochenmanz/dapr-php-sdk:^2.0
```

The two packages declare the same classes, so they conflict and cannot be installed together. The PSR-4 root moved
from `src/lib` to `src`; this only matters if you referenced files inside the package by path.

## 3. Create the client

1.x built the client with a builder and put every call on the client. 2.0 groups the calls by building block, one
handler per property, and the methods have short names (`save`, `get`, `publish`, ...).

```php
// 1.x
$client = \Dapr\Client\DaprClient::clientBuilder()->build();
$client->saveState(storeName: 'statestore', key: 'key', value: 'value');

// 2.0
$client = \Dapr\Client\DaprClient::create();
$client->state->save('statestore', new \Dapr\State\StateItem('key', 'value'));
```

`DaprClient::create()` finds the sidecar through `DAPR_HTTP_ENDPOINT`, else `http://localhost:` plus `DAPR_HTTP_PORT`
(default 3500), and sends `DAPR_API_TOKEN` when it is set. Pass your own Guzzle client, logger or
`ReentrancyTokenContext` as arguments. The Symfony bundle and the Laravel provider register a ready client.

`clientBuilder()`, `DaprClientBuilder`, `withSerializationConfig()` and `withDeserializationConfig()` are removed.

| 1.x method on `$client` | 2.0 |
| --- | --- |
| `getState`, `getStateAndEtag`, `getBulkState` | `$client->state->get` (returns a `StateItem` with the ETag), `getBulk` |
| `saveState`, `trySaveState`, `saveBulkState` | `$client->state->save` (takes one or more `StateItem`s) |
| `deleteState`, `tryDeleteState` | `$client->state->delete` (takes any number of keys or `DeleteTransactionRequest`s) |
| `executeStateTransaction` | `$client->state->transaction` |
| the `…Async` variants | the HTTP client has no `...Async` methods; use `Dapr\Concurrency\Concurrent::all()` |
| `publishEvent` | `$client->pubsub->publish` |
| `invokeMethod` | `$client->invoke->invokeMethod` (the PSR-7 response), or `$client->invoke->invoke` (the decoded body) |
| `invokeBinding` | `$client->binding->send` |
| `getSecret`, `getBulkSecret` | `$client->secret->get`, `getBulk` |
| `invokeActorMethod`, `getActorState`, `saveActorState`, `createActorReminder`, `getActorReminder`, `deleteActorReminder`, `createActorTimer`, `deleteActorTimer` | `$client->actor->…` |
| the actor reminder and timer methods (`createActorReminder`, `deleteActorReminder`, `createActorTimer`, `deleteActorTimer`, and the actor's `createReminder()`, `deleteReminder()`, `createTimer()`, `deleteTimer()`) | return `void` and throw a `DaprException` unless the sidecar answers `204`, where 1.x returned a bool; drop any `if (!$actor->createTimer(...))` check and catch `DaprException` instead |
| `isDaprHealthy()` | `$client->sidecar->isHealthy()` |
| `getMetadata()` | `$client->metadata->get()` |
| `shutdown(afterRequest: …)` | `$client->sidecar->shutdown()`, or `register_shutdown_function($client->sidecar->createShutdownHandler())` |

**Errors.** `DaprException` now extends `RuntimeException`. `getDaprErrorCode()` returns the sidecar's `errorCode` or
null (1.x threw when it was unset), and `getStatusCode()` is new. A sidecar that cannot be reached throws
`SidecarUnavailable`, a `DaprException`, instead of Guzzle's `ConnectException`. `serializeToArray()` and
`deserializeFromArray()` are removed. Every SDK exception implements `Dapr\Exceptions\DaprThrowable`. The namespace is
now `Dapr\Exceptions` (1.x: `Dapr\exceptions`); update your imports. See
[Error handling](docs/client.md#error-handling). Runtime failures from the SDK no longer escape `catch (DaprThrowable)`
as bare `\TypeError`s or `\RuntimeException`s: a response of the wrong shape throws `MalformedResponse`, the actor
cache throws `CacheFailure`, the workflow `Registry` throws `RegistryException` (all three still extend
`\RuntimeException` or `DaprException`; workflow failure details for unregistered handlers now report
`Dapr\Workflow\Runtime\RegistryException` as `errorType` instead of `RuntimeException`), and `WorkflowRuntime::start()`
on a running or used runtime throws `IllegalStateTransition`, a `\LogicException`, so any `catch (\RuntimeException)`
around it must catch `IllegalStateTransition` or `DaprThrowable` instead. JSON encoding errors (`\JsonException`) and
caller-contract validation errors (`\InvalidArgumentException`, `\LogicException`) remain standard SPL exceptions.

The deprecated 1.x classes are gone: `Dapr\DaprClient` and `Dapr\Client` (the old clients), `Dapr\SecretManager`,
`Dapr\PubSub\Publish`, `Dapr\State\StateManagerOld` and `Dapr\State\TransactionalStateOld`.

**Tightened HTTP client contracts.**

- A per-call `Dapr-Api-Token` header (in any case) no longer overrides the configured `DAPR_API_TOKEN`; the configured
  token is always sent.
- Every client handler rejects empty, `.` and `..` identifiers (`storeName`, `key`, `topic`, `instanceId`, etc.) with
  `InvalidArgumentException` before any request; `invoke()` and `invokeMethod()` reject an empty method name or one
  containing a `.` or `..` segment.
- Opt-in retries (`DaprClient::create(retries: n)`) repeat idempotent calls that received `503` or no response (dropped
  or timed-out connection) after normalising the request path, and never retry service invocations (whether targeted via
  `/v1.0/invoke/`, the `dapr-app-id` header, or Basic Auth with username `dapr-app-id`), actor calls, output bindings,
  or configuration register/unsubscribe calls. Other Basic Auth credentials (such as proxy credentials on a metadata
  `GET`) still retry.
- `DaprAppBuilder` passes its configured `logger()` to the default sidecar HTTP client as well as the callback handlers
  and runtime.

## 4. Replace `App` with the app callback handler

1.x served your routes and the sidecar's callbacks from `Dapr\App`, configured through php-di keys such as
`dapr.actors` and `dapr.subscriptions`. 2.0 only answers the sidecar. Your own routes belong to your framework, or to a
fallback handler.

```php
// 1.x
$app = \Dapr\App::create(configure: fn(\DI\ContainerBuilder $builder) => $builder->addDefinitions([
    'dapr.actors' => [Counter::class],
    'dapr.subscriptions' => [new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders')],
]));
$app->post('/orders', function (#[\Dapr\Attributes\FromBody] \Dapr\PubSub\CloudEvent $event) {
    // ...
});
$app->start();

// 2.0
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->actors(['Counter' => Counter::class])
    ->topic(
        new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders'),
        static function (\Dapr\AppCallback\TopicEvent $event): \Dapr\AppCallback\DeliveryStatus {
            // $event->event is the CloudEvent
            return \Dapr\AppCallback\DeliveryStatus::SUCCESS;
        },
    )
    ->fallback($yourOwnRoutes) // optional PSR-15 handler for every other request
    ->build();

$response = $handler->handle($serverRequest);
```

See [Hosting the app callbacks](docs/hosting.md#hosting-the-app-callbacks) for the plain-PHP host, Symfony and Laravel.

Removed with `App`:

- `$app->get()`, `post()`, `any()`, `start()`, `process()`, `run()` and `use_middleware()`.
- Parameter injection into route callbacks, including `#[FromBody]` and `Dapr\Deserialization\InvokerParameterResolver`.
- The php-di configuration keys (`dapr.actors`, `dapr.subscriptions`, `dapr.http.middleware.*`, `dapr.serializers.*`,
  `dapr.deserializers.*` and the rest).
- `Dapr\PubSub\Subscriptions`. Register subscriptions with `DaprAppBuilder::topic()`.

The callbacks answer slightly differently:

- Actor callbacks answer exactly `200` on success. Deactivation answered `204` before. An unknown actor type, unknown
  method or unresolvable actor answers `404` instead of `500`.
- An unhealthy `HealthCheck` answers `503` on `GET /healthz` instead of `500`.
- A topic handler returns a `DeliveryStatus` (`SUCCESS`, `RETRY`, `DROP`), or nothing for success. A CloudEvent with an
  empty `id`, `source` or `type` is dropped.
- Literal route segments match percent-decoded, so `/t/a%3Ab` and `/t/a:b` are one route. Registering both throws
  when the handler is built.

## 5. Actors

**Actor types are configured, not annotated.** The `#[DaprType]` attribute is removed. Name the type when you register
the actor and when you call it:

```php
// 1.x
#[\Dapr\Actors\Attributes\DaprType('Counter')]
class Counter extends \Dapr\Actors\Actor implements ICounter { /* ... */ }
$counter = $actorProxy->get(ICounter::class, $id);

// 2.0
class Counter extends \Dapr\Actors\AbstractActor implements ICounter { /* ... */ }
$builder->actors(['Counter' => Counter::class]);
$counter = $actorProxy->get(ICounter::class, $id, 'Counter');
```

**Hosted actors expose only an interface.** The runtime answers method and timer callbacks only for methods declared
on an interface marked `#[\Dapr\Actors\Attributes\ActorInterface]` that the registered class implements; 1.x let the
sidecar call any public method. Any other name answers `404 ERR_ACTOR_NOT_FOUND`, so an unmarked 1.x actor fails on
its first call. Mark the interface, and include the methods your timers call. Lifecycle and reminder callbacks do not
need it. See [The remote interface](docs/actors.md#the-remote-interface).

**Actor registration validates classes upfront.** `ActorConfig` and `DaprAppBuilder::actors()` reject unservable
registrations immediately with an `InvalidArgumentException` naming the class: interfaces, abstract classes, classes
that do not implement `Actor`, and remote interfaces whose methods declare more than one parameter (matching the
proxy's single-argument rule). Previously these failed per request or not at all.

```php
#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter { public function increment(int $amount): void; }
```

**Proxies are built at runtime.** The proxy generators (`ProxyFactory`, `CachedGenerator`, `DynamicGenerator`,
`FileGenerator`, `ExistingOnly`, `GenerateProxy`) and their configuration are removed. Create the proxy from the
client's actor handler: `new \Dapr\Actors\ActorProxy($client->actor)`. The proxy still implements the interface you
pass, which must be an interface.

**Methods and named arguments use camelCase.** This affects every class you extend or call:

| 1.x | 2.0 |
| --- | --- |
| `get_id()`, `on_activation()`, `on_deactivation()` | `getId()`, `onActivation()`, `onDeactivation()` |
| `create_reminder()`, `get_reminder()`, `delete_reminder()` | `createReminder()`, `getReminder()`, `deleteReminder()` |
| `create_timer()`, `delete_timer()` | `createTimer()`, `deleteTimer()` |
| `ActorReference::get_actor_id()`, `get_actor_type()` | `getActorId()`, `getActorType()` |
| `new ActorReference(id: …, actor_type: …)` | `new ActorReference(id: …, actorType: …)` |
| `ActorConfig(actor_name_to_type: …, idle_timeout: …, scan_interval: …, drain_timeout: …, drain_enabled: …)` | `ActorConfig(actors: …, idleTimeout: …, scanInterval: …, drainTimeout: …, drainEnabled: …)` |

Your actor interfaces can keep their own method names; only the SDK's methods changed.

**`ActorRuntime` and `ActorStateManager` take an `ObjectFactory`** instead of a `DI\FactoryInterface`. Without a
container, `ConstructorObjectFactory` fills constructor parameters from the runtime arguments and the services you
register. With php-di, wrap the container:

```php
// 1.x
$runtime = new \Dapr\Actors\ActorRuntime($config, new \Dapr\Actors\ActorStateManager($config, $container, $logger), $container, $logger);

// 2.0
$factory = new \Dapr\Bridge\PhpDi\PhpDiObjectFactory($container);
$runtime = new \Dapr\Actors\ActorRuntime($config, new \Dapr\Actors\ActorStateManager($config, $factory, $logger), $factory, $logger);
```

`DaprAppBuilder`, the Symfony bundle and the Laravel provider do this for you.

**State objects are stricter.**

- `ActorState::init()` throws `Dapr\Exceptions\IllegalStateTransition` when a property was assigned before it, or when
  it runs twice. 1.x silently discarded such writes. Declare defaults on properties instead of assigning them in the
  constructor; otherwise every call to that actor type answers `404`.
- Each constructor parameter must use its own `ActorState` subclass. `ActorConfig` rejects two parameters of the same
  state class, because they would share one namespace and overwrite each other's cached keys.
- A failed turn rolls back the whole activation. Deactivation clears the actor's file cache after the turn commits,
  so the next activation reads the current state.

## 6. State

**Consistency is an enum.** The `Dapr\consistency\*` classes (`EventualFirstWrite::instance()` and the others) are
replaced by `Dapr\Consistency\Consistency`.

```php
// 1.x
$client->getState('statestore', 'key', consistency: \Dapr\consistency\StrongFirstWrite::instance());
#[\Dapr\State\Attributes\StateStore('statestore', \Dapr\consistency\EventualLastWrite::class)]

// 2.0
$client->state->get('statestore', 'key', consistency: \Dapr\Consistency\Consistency::StrongFirstWrite);
#[\Dapr\State\Attributes\StateStore('statestore', 'eventual-last-write')] // a Consistency value
```

**`StateManager` uses camelCase and returns `StateItem`.**

| 1.x | 2.0 |
| --- | --- |
| `new StateManager($client)` | `new StateManager($client->state)` |
| `save_state(store_name: …, item: …)` | `save(storeName: …, item: …)` |
| `load_state(store_name: …, key: …)` | `get(storeName: …, key: …)`, which returns a `StateItem` (`value`, `etag`, metadata) |
| `delete_keys()`, `save_object()`, `load_object()` | `deleteKeys()`, `saveObject()`, `loadObject()` |

`IManageState` is removed: type-hint `StateManager`. [Rector](https://getrector.com/) can apply the state and actor
method renames for you:

```php
use Dapr\Actors\Actor;
use Dapr\State\StateManager;
use Rector\Config\RectorConfig;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\ValueObject\MethodCallRename;

return RectorConfig::configure()
    ->withPaths([__DIR__ . '/src'])
    ->withConfiguredRule(RenameMethodRector::class, [
        new MethodCallRename(Actor::class, 'create_reminder', 'createReminder'),
        new MethodCallRename(Actor::class, 'get_reminder', 'getReminder'),
        new MethodCallRename(Actor::class, 'delete_reminder', 'deleteReminder'),
        new MethodCallRename(Actor::class, 'create_timer', 'createTimer'),
        new MethodCallRename(Actor::class, 'delete_timer', 'deleteTimer'),
        new MethodCallRename(StateManager::class, 'save_state', 'save'),
        new MethodCallRename(StateManager::class, 'load_state', 'get'),
        new MethodCallRename(StateManager::class, 'delete_keys', 'deleteKeys'),
        new MethodCallRename(StateManager::class, 'save_object', 'saveObject'),
        new MethodCallRename(StateManager::class, 'load_object', 'loadObject'),
    ]);
```

Named arguments (`store_name:` and the others) are not renamed by these rules; update them by hand.

**Writes and deletes with an ETag are conditional.** A save, transaction upsert, `StateHandler::delete()` or
`DeleteTransactionRequest` carrying a non-empty ETag always sends `first-write` concurrency, even when `last-write` was
requested, so the precondition is enforced; an empty ETag adds no match condition. Conditional `delete()` needs
explicit `DeleteTransactionRequest` objects.

**Failed writes throw and spent ETags are refused.** `save()` and `delete()` (1.x: `trySaveState()`, `tryDeleteState()`)
throw `Dapr\Exceptions\EtagConflict` when the ETag no longer matches and `DaprException` for any other failure (1.x
returned `false` for every failure). `get()` returns a `StateItem` instead of `['value' => ..., 'etag' => ...]`.
On `StateManager`, `save()` with an ETag, `saveObject()` and `deleteKeys()` throw
`Dapr\Exceptions\SaveStateFailure` or `DeleteStateFailure` when the sidecar rejects the write, such as on an ETag
mismatch. 1.x returned silently. Spent-ETag checks apply in both write orders when the loaded object held at least one
ETag:
- `saveObject()` → `saveObject()` or `commit()` → `saveObject()`: `StateManager::saveObject()` refuses to resend ETags
  already spent by an earlier save or `TransactionalState::commit()`, throwing `StaleObjectEtags` without sending a
  request unless an explicit last-write consistency is passed. Call `loadObject()` (or `begin()`) again first. Objects
  loaded with no ETags are not marked spent, so repeated untagged saves on a last-write store still succeed.
- `saveObject()` → `commit()`: `TransactionalState::commit()` refuses to send ETags already spent by `saveObject()`
  (throwing `StaleObjectEtags` without sending a request), and marks the object's ETag snapshot spent after a successful
  commit only when at least one operation actually carried an ETag (committing only new, untagged properties leaves
  other loaded ETags unspent).

**`TransactionalState` is stricter.**

- It takes a `StateManager` and a logger: `new SomeState($stateManager, $logger)`.
- `begin()` throws `TransactionNotBegun` when a property was assigned before the first `begin()`, because that write
  was never persisted. Declare property defaults instead of assigning them in the constructor.
- A second `begin()` reloads every key and starts a new transaction. In 1.x it recorded a delete for every loaded key.
- `begin(prefix: …)` commits under the prefixed keys. 1.x read with the prefix and wrote without it.

## 7. Serialization

The configurable serializer is removed: `Dapr\Serialization\*`, `Dapr\Deserialization\*`, `ISerializer`,
`IDeserializer`, `SerializationConfig`, `DeserializationConfig`, custom (de)serializers, and the `#[ArrayOf]`,
`#[AsClass]` and `#[AlwaysObject]` attributes. `Dapr\Formats` is removed as well.

- Outgoing values are JSON-encoded. Implement `JsonSerializable` to control a class's JSON. Fixed `DateInterval`s
  encode as ISO 8601 duration strings (in workflow payloads too); relative date-string intervals
  (`DateInterval::createFromDateString()`) and mixed-sign intervals throw `JsonException`.
- Workflow replay note: fixing timed `waitForExternalEvent()` calls created after an earlier wait claims a buffered
  event (issue #97 A) is deferred to a separate ticket that introduces replay versioning or a timer origin marker so
  pre-existing histories keep their exact sequence-ID allocations.
- Incoming values are hydrated into the type you ask for (`as`; 1.x `StateHandler` called it `asType`; or the declared type of a property or
  parameter). A class with a static `fromArray()` builds itself. Otherwise constructor arguments and public properties
  are filled recursively from their declared types. Dates are ISO-8601 strings with six fractional digits, and backed
  enums use their value.
- Arrays are not typed: a property declared `array` receives decoded JSON arrays. Hydrate the elements yourself, or
  wrap them in a class with `fromArray()`, where 1.x used `#[ArrayOf]`.
- An `as` type that names no existing class and no raw type (`array`, `mixed`, `string`, `int`, `float`, `bool`,
  `object`, `null`) throws `InvalidArgumentException`. 1.x returned the raw data.

## 8. Pub/Sub

- `Topic` takes the pub/sub handler and a logger: `new Topic('pubsub', 'topic', $client->pubsub, $logger)`. Its
  `publish()` argument `content_type` is now `contentType`, and it throws `DaprException` on failure instead of
  returning `false`.
- Or publish directly with `$client->pubsub->publish(...)`. `publishBulk()` is new.
- Subscribing moved to `DaprAppBuilder::topic()` (see step 4).

## 9. Framework bridges and cache

- **Removed config keys.** Remove `grpc_port`, `log_level` and `state.default_store` from Symfony's `dapr`
  configuration and Laravel's `config/dapr.php`. Nothing read them: Symfony rejects them as unrecognized options, and
  Laravel no longer publishes them. Configure sidecar endpoints and ports through `DAPR_HTTP_ENDPOINT`,
  `DAPR_HTTP_PORT`, `DAPR_GRPC_ENDPOINT` and `DAPR_GRPC_PORT` (read by `SidecarConfig`). In Laravel apps with an older
  published `config/dapr.php` that pins `http_port`, remove that line or set it to `null` so environment variables take
  effect.
- **Consistent config errors.** Invalid Laravel `config/dapr.php` values now throw `InvalidArgumentException` naming
  the key, matching the Symfony bridge, instead of a `TypeError` from deep inside the provider.
- **Signed Symfony cache entries.** `DaprCachePool` with a `serializationKey` no longer returns entries without the
  signed, versioned envelope (written by an earlier build, or planted in the store): they are cache misses, so each is
  recomputed and saved signed on first use. Without a key, such legacy entries are still read.

## 10. Middleware

`RequestMiddleware`, `ResponseMiddleware` and the default middleware (`ActorToken`, `TokenAuth`, `Tracing`,
`ApplicationJson`) still exist. They are configured with `Dapr\Middleware\HttpMiddlewareConfiguration` and passed to
`DaprAppBuilder::middleware()`, instead of the `dapr.http.middleware.request` and `dapr.http.middleware.response`
container keys. `HttpMiddlewareConfiguration::defaults()` gives you the default stack.

## 11. Renamed types

| 1.x | 2.0 |
| --- | --- |
| `Dapr\exceptions\*` | `Dapr\Exceptions\*` |
| `Dapr\Actors\Actor` (base class) | `Dapr\Actors\AbstractActor` |
| `Dapr\Actors\IActor` | `Dapr\Actors\Actor` |
| `Dapr\Actors\IActorReference` | `Dapr\Actors\ActorReference` |
| `Dapr\State\IManageState` | `Dapr\State\StateManager` |
| `Dapr\Middleware\IRequestMiddleware`, `IResponseMiddleware` | `RequestMiddleware`, `ResponseMiddleware` |
| `Dapr\Actors\Internal\Caches\*` (`CacheInterface`, `FileCache`, `MemoryCache`) | `Dapr\Actors\Cache\*` |
| `getState(..., asType: ...)` and the other `asType:` arguments | `get(..., as: ...)` |

## Checklist

- [ ] PHP 8.5, Dapr 1.19, `jochenmanz/dapr-php-sdk` installed and `dapr/php-sdk` removed.
- [ ] `DaprClient::create()` (or your framework's client) instead of `clientBuilder()`, and calls through
      `$client->state`, `->pubsub`, `->actor` and the other handlers.
- [ ] `App` replaced by `DaprAppBuilder`, the Symfony bundle or the Laravel provider; your own routes moved to your
      framework or a fallback handler.
- [ ] Actor types passed to `actors([...])` and `ActorProxy::get()`; `#[DaprType]` removed.
- [ ] Every hosted actor method and timer callback declared on an interface marked `#[ActorInterface]`.
- [ ] SDK methods and named arguments renamed to camelCase.
- [ ] `Consistency` enum instead of the consistency classes.
- [ ] No property assignments in `ActorState` or `TransactionalState` constructors.
- [ ] Custom serializers replaced by `JsonSerializable` and `fromArray()`.
- [ ] Renamed types and the `as:` argument updated (step 11).
- [ ] Removed `grpc_port`, `log_level` and `state.default_store` from Symfony/Laravel config (step 9).
- [ ] Code that caught Guzzle exceptions from client calls catches `DaprException` or `SidecarUnavailable`.
- [ ] Callers that expected `204` or `500` from actor and health callbacks updated.
