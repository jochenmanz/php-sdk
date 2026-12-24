# Upgrading from 1.x to 2.0

This guide takes an application from `dapr/php-sdk` 1.2 to 2.0. Follow the steps in order: each one builds on the one
before. The app will not run again until step 8, so work on a branch.

The main difference: 2.0 is a library, not an app framework. The `App` class, its router and its php-di configuration are
gone. A PSR-15 handler answers the calls of the sidecar, and your own routes belong to your framework or your router.
Client calls, state objects, actors and subscriptions work much as before, with new names.

What 2.0 adds is in the [changelog](CHANGELOG.md).

## Changes that cause no error

Most changes make PHP or the SDK report an error. These do not, so read them first:

| What changes | Step |
| --- | --- |
| Methods of yours that override `on_activation()`, `on_deactivation()` or `do_health_check()` are no longer called until you rename them. | [2](#2-rename-methods-with-rector) |
| `onActivation()` runs before every call to an actor, not once. A timer that you create there starts again with every call, and a reminder that you deleted comes back. | [8](#8-actors) |
| Methods that returned `true` on success return nothing and throw on failure. A check such as `if (!$this->create_timer(...))` now always takes the failure branch. | [4](#4-client), [8](#8-actors) |
| An actor that still gets its state in the constructor may work, but nothing is saved: a container can create the class by itself now. | [8](#state-of-actors) |
| `array` properties, parameters and return values hold decoded JSON. `#[ArrayOf]` no longer turns the elements into objects. | [5](#5-serialization) |
| Reminders that 1.x created are still stored in Dapr. Their data arrives as JSON text. | [8](#8-actors) |
| A call to the sidecar fails after 60 seconds. 1.x waited without a limit. | [4](#4-client) |

## 1. Requirements

| | 1.2 | 2.0 |
| --- | --- | --- |
| PHP | 8.0 | 8.5 |
| Dapr | 1.x | tested with 1.19 |
| Guzzle's HTTP client | 7 | not needed; if your app uses `guzzlehttp/guzzle` itself, require it in your `composer.json` |
| PHP extensions | curl, json, mbstring | ctype, curl, filter, json, mbstring |

The SDK no longer installs php-di, FastRoute, Monolog, `nyholm/psr7` and `laminas/laminas-httphandlerrunner`. If your code
uses them, add them to your own `composer.json` in step 3.

## 2. Rename methods with Rector

All methods, properties and named arguments are now in camelCase. [Rector](https://getrector.com/) renames most methods for
you. **Do this while 1.2 is still installed**, because Rector needs the old classes to recognize the calls. Stay on the PHP
version that your app runs on now: Composer does not install 1.2 on PHP 8.5.

Install it with `composer require --dev rector/rector`, or in a folder of its own if its requirements conflict with yours. In that
case, add `--autoload-file vendor/autoload.php` when you run it. Save this as `rector.php`, list all folders with PHP code, and run
`vendor/bin/rector process`:

```php
use Rector\Config\RectorConfig;
use Rector\Renaming\Rector\MethodCall\RenameMethodRector;
use Rector\Renaming\ValueObject\MethodCallRename;

$methods = [
    'Dapr\Actors\IActor' => [
        'get_id' => 'getId',
        'on_activation' => 'onActivation',
        'on_deactivation' => 'onDeactivation',
        'create_reminder' => 'createReminder',
        'get_reminder' => 'getReminder',
        'delete_reminder' => 'deleteReminder',
        'create_timer' => 'createTimer',
        'delete_timer' => 'deleteTimer',
    ],
    'Dapr\Actors\HealthCheck' => ['do_health_check' => 'doHealthCheck'],
    'Dapr\State\IManageState' => [
        'save_object' => 'saveObject',
        'load_object' => 'loadObject',
    ],
    'Dapr\exceptions\DaprException' => ['get_dapr_error_code' => 'getDaprErrorCode'],
];

$renames = [];
foreach ($methods as $class => $names) {
    foreach ($names as $old => $new) {
        $renames[] = new MethodCallRename($class, $old, $new);
    }
}

return RectorConfig::configure()
    ->withPaths([__DIR__ . '/src', __DIR__ . '/public', __DIR__ . '/tests'])
    ->withConfiguredRule(RenameMethodRector::class, $renames);
```

Rector misses calls on variables without a known type. This finds what is left; name your folders at the end. For `load_state()`,
`save_state()` and `delete_keys()` of a `StateManager`, see [step 6](#6-state). For `save_state()` and `roll_back()` of an actor's state,
see [step 8](#state-of-actors):

```bash
grep -rnE '(->|function )(get_id|on_(de)?activation|(create|get|delete)_(reminder|timer)|save_state|roll_back|load_state|delete_keys|(save|load)_object|do_health_check|get_actor_(id|type)|get_dapr_error_code)\(' src public tests
```

Rector does not rename named arguments and properties. Rename these by hand:

| 1.x | 2.0 |
| --- | --- |
| `due_time:`, `$due_time` (`Timer`, `Reminder`) | `dueTime:`, `$dueTime` |
| `actor_type:` (`ActorReference`), `override_type:` (`ActorProxy::get()`) | `actorType:` |
| `max_stack_depth:` (`ReentrantConfig`) | `maxStackDepth:` |
| `asType:` and `dataType:` (client) | `as:` |
| `pubsubname:`, `$pubsubname` (`Subscription`) | `pubsubName:`, `$pubsubName` |

Then rename the classes. Search for the old names, also in configuration files:

| 1.x | 2.0 |
| --- | --- |
| `Dapr\Actors\IActor`, `Dapr\Actors\ActorTrait` | the base class `Dapr\Actors\Actor`, which keeps its name: extend it |
| `Dapr\Actors\IActorReference` | `Dapr\Actors\ActorReference` |
| `Dapr\State\IManageState` | `Dapr\State\StateManager` |
| `Dapr\DaprClient` (the client before 1.2) | `Dapr\Client\DaprClient`, see [step 4](#4-client) |
| `Dapr\exceptions\SaveStateFailure` | `Dapr\Exceptions\DaprException`; for an outdated ETag its subclass `EtagConflict` |
| `Dapr\exceptions\Http\NotFound`, `Dapr\exceptions\Http\HttpException` | removed; to answer an invoked method with a 404, return a PSR-7 response |
| `Dapr\exceptions\StateAlreadyCommitted` | `Dapr\Exceptions\IllegalStateTransition` |
| other `Dapr\exceptions\…` | `Dapr\Exceptions\…` |
| `Dapr\consistency\…` | the enum `Dapr\Consistency\Consistency`, see [step 6](#6-state) |

## 3. Update the package

Switch to PHP 8.5. Until 2.0 is released, install it from this repository:

```bash
composer config repositories.dapr-php-sdk git https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main -W
```

After the release, this is enough:

```bash
composer require dapr/php-sdk:^2.0 -W
```

If you keep php-di and FastRoute for your own routes, as step 7 shows, add them and whatever else you used through the SDK:

```bash
composer require php-di/php-di:^7.1 nikic/fast-route:^1.3 monolog/monolog
```

php-di 7 has an [upgrade guide](https://php-di.org/doc/migration/7.0.html) of its own.

## 4. Client

```php
// 1.x
$client = \Dapr\Client\DaprClient::clientBuilder()->withLogger($logger)->build();
$client->saveState('statestore', 'key', 'value');
$value = $client->getState('statestore', 'key', asType: 'string');
```

```php
// 2.0
$client = \Dapr\Client\DaprClient::create(logger: $logger);
$client->state->save('statestore', new \Dapr\State\StateItem('key', 'value'));
$value = $client->state->get('statestore', 'key', as: 'string')->value;
```

`create()` finds the sidecar through `DAPR_HTTP_ENDPOINT` or `DAPR_HTTP_PORT` and sends `DAPR_API_TOKEN`. For another
address, which 1.x took in `useHttpClient()`, pass `sidecar: new \Dapr\Client\SidecarConfig('http://localhost:3501', apiToken: $token)`. The environment is then not read.

The key, the value and all options of a write are in the `StateItem`:

```php
// 2.0
$client->state->save('statestore', new \Dapr\State\StateItem(
    key: 'order-1',
    value: $order,
    consistency: \Dapr\Consistency\Consistency::StrongFirstWrite, // optional, like the rest
    etag: $etag,
    metadata: ['ttlInSeconds' => 3600],
));
```

Calls are grouped by building block. Unless the table says otherwise, arguments and results are the same as in 1.x:

| 1.x method of `$client` | 2.0 |
| --- | --- |
| `getState()` | `state->get()`, which returns a `StateItem`; read its `value` |
| `getStateAndEtag()` | `state->get()`; the `StateItem` has `value` and `etag` instead of array keys |
| `getBulkState()` | `state->getBulk()`, with a `BulkStateItem` per key: `value` and `etag` instead of array keys |
| `saveState()`, `trySaveState()`, `saveBulkState()` | `state->save($storeName, ...$items)` with one or more `StateItem`s |
| `deleteState()`, `tryDeleteState()` | `state->delete($storeName, ...$keys)`; to check the ETag, pass the `StateItem` instead of the key |
| `executeStateTransaction()` | `state->transaction()`, with `StateTransactionRequest::upsert($key, $value, $consistency, $etag, $metadata)` and `::delete($key, $consistency, $etag, $metadata)` instead of the two request classes. The consistency moved before the ETag, as in `StateItem` |
| `publishEvent()` | `pubsub->publish()` |
| `invokeMethod()` | `invoke->invokeMethod($appId, $methodName, $data, $httpMethod)`: the HTTP method moved behind the data and is `POST` by default, `metadata` is now `headers`, and an app in another namespace is `'app.namespace'` instead of an `AppId`. `invoke->invoke()` returns the decoded body |
| `invokeBinding()` | `binding->send($bindingName, $operation, json_encode($data), $metadata)` |
| `createInvokeBindingRequest()` | not needed; `binding->send()` takes the values |
| `getSecret()`, `getBulkSecret()` | `secret->get()`, `secret->getBulk()` |
| `invokeActorMethod()` | `actor->invoke($actorReference, $method, $parameter)`. There is no HTTP method to choose, because Dapr does not pass it on to the actor |
| `getActorState()`, `saveActorState()` | no replacement: state belongs to the actor. Give it a method that returns or changes the value |
| `createActorReminder()`, `getActorReminder()`, `deleteActorReminder()` | `actor->createReminder()`, `actor->getReminder()`, `actor->deleteReminder()` |
| `createActorTimer()`, `deleteActorTimer()` | `actor->createTimer()`, `actor->deleteTimer()` |
| `isDaprHealthy()` | `sidecar->isHealthy()` |
| `getMetadata()` | `metadata->get()` |
| `shutdown(false)` | `sidecar->shutdown()` |
| `shutdown()`, at the end of the request | `register_shutdown_function($client->sidecar->createShutdownHandler())` |
| `$serializer`, `$deserializer` | removed, see [step 5](#5-serialization) |

The old clients `Dapr\DaprClient` and `Dapr\Client\DaprHttpClient` are gone too. Replace `$oldClient->get('/invoke/…')` and similar calls with the methods above.

**Writes throw.** No method returns `false` for a failure any more. Saving, deleting, publishing and creating timers and
reminders return nothing and throw a `DaprException` instead. A save or delete with an outdated ETag throws its subclass
`EtagConflict`:

```php
// 1.x
if (!$client->trySaveState('statestore', 'key', $value, $etag)) {
    // someone else changed it
}
```

```php
// 2.0
$item = $client->state->get('statestore', 'key');
try {
    $client->state->save('statestore', $item->withValue($newValue)); // keeps the ETag
} catch (\Dapr\Exceptions\EtagConflict) {
    // someone else changed it
}
```

**Exceptions.** Replace `catch` blocks for Guzzle exceptions: a sidecar that does not answer now throws
`Dapr\Exceptions\SidecarUnavailable`, a `DaprException`. `DaprException::getDaprErrorCode()` returns `null` when there is no
code; the property `$dapr_error_code` and the methods `serialize_to_array()` and `deserialize_from_array()` are gone.
All exceptions are listed under [Error handling](docs/client.md#error-handling).

**Timeouts.** A call fails after 60 seconds, a connection attempt after 5. If you call slow services, pass a larger
value, or `null` for no limit: `DaprClient::create(timeout: 300.0)`.

**Names.** An empty store, key, topic or method name throws an `InvalidArgumentException`, and so do `.` and `..`.

**Calls at the same time.** The `…Async()` methods and their promises are gone. Run closures together instead:

```php
// 1.x
$promises = [$client->getStateAsync('statestore', 'a'), $client->getStateAsync('statestore', 'b')];
[$a, $b] = \GuzzleHttp\Promise\Utils::unwrap($promises);
```

```php
// 2.0
[$a, $b] = \Dapr\Concurrency\Concurrent::all(
    static fn() => $client->state->get('statestore', 'a')->value,
    static fn() => $client->state->get('statestore', 'b')->value,
);
```

`all()` takes closures as separate arguments. Unpack an array with `...`; its keys are kept. See
[Concurrency](docs/concurrency.md).

## 5. Serialization

`Dapr\Serialization`, `Dapr\Deserialization` and `Dapr\Formats` are removed, with all serializers, their configuration and
the attributes `#[ArrayOf]`, `#[AsClass]` and `#[AlwaysObject]`. Values are plain JSON:

- **Writing:** public properties are encoded. Implement PHP's `JsonSerializable` to change that.
- **Reading:** a class with a static method `fromArray(array $data)` builds itself. Any other class is filled through its
  constructor and public properties. 1.x did not call the constructor. In 2.0 each constructor parameter needs a value in the
  JSON, under its name, or a default. A value that does not fit the type in `as` throws an `InvalidArgumentException`.

| 1.x | 2.0 |
| --- | --- |
| `ISerialize::serialize()` in your own class | `JsonSerializable::jsonSerialize()` |
| `IDeserialize::deserialize()` in your own class | static `fromArray(array $data)` |
| `#[ArrayOf(Line::class)]` in a class of your own | a `fromArray()` in that class |
| `#[ArrayOf(Line::class)]` in a state object or on a method of an actor interface | build the objects where you use them, see below |
| `#[AlwaysObject]` | cast to `(object)` in `jsonSerialize()` |
| a serializer registered for a class that is not yours | convert the value in the class that contains it |
| `as` with an unknown class name, which returned the raw data | throws `InvalidArgumentException` |

This class shows all of them:

```php
// 2.0
class Order implements \JsonSerializable
{
    public string $id;
    /** @var Line[] */
    public array $lines = [];
    public array $labels = [];
    public ?Money $total = null;
    public ?\DateTimeImmutable $placed_at = null;

    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'lines' => $this->lines,
            'labels' => (object) $this->labels, // was #[AlwaysObject]
            'total' => $this->total,
            'placed_at' => $this->placed_at,
        ];
    }

    public static function fromArray(array $data): self
    {
        $order = new self();
        $order->id = $data['id'];
        $order->lines = array_map(Line::fromArray(...), $data['lines'] ?? []); // was #[ArrayOf(Line::class)]
        $order->labels = $data['labels'] ?? [];
        $order->total = isset($data['total']) ? Money::parse($data['total']) : null;
        $order->placed_at = isset($data['placed_at']) ? new \DateTimeImmutable($data['placed_at']) : null;

        return $order;
    }
}
```

**Arrays of objects in state objects.** After loading, such a property holds plain arrays, and after you add an object, a mix of both.
Convert it before you use the elements:
`array_map(fn(Line|array $line) => is_array($line) ? Line::fromArray($line) : $line, $this->state(CartState::class)->lines)`. In the same way, a
proxy method that returns an `array` gives you decoded JSON.

**Classes stored as text or a number.** `fromArray()` receives arrays only. If your class writes itself as a single value,
such as `"12.50 EUR"`, the SDK cannot build it from that value and throws `InvalidArgumentException`. Backed enums, dates and
`DateInterval` are the exceptions. Give the class a method of its own, such as `Money::parse()` above, and call it from the
`fromArray()` of every class that contains it. Where such a class is the whole value, read it with `as: 'string'` and
parse it. Where it is a public property of a state object or the parameter of an actor method, declare a `string` there.

Dates are now written with microseconds (`2026-12-23T20:08:18.663094+00:00`). Dates that 1.x stored can still be read. If
another service expects the old format, write `$date->format(DATE_ATOM)` in `jsonSerialize()`.

## 6. State

**Consistency** is an enum. This also applies to `#[StateStore]`:

```php
// 1.x
use Dapr\consistency\StrongFirstWrite;

#[\Dapr\State\Attributes\StateStore('statestore', StrongFirstWrite::class)]
class Statistics extends \Dapr\State\TransactionalState { /* ... */ }

$client->getState('statestore', 'key', consistency: StrongFirstWrite::instance());
```

```php
// 2.0
use Dapr\Consistency\Consistency;

#[\Dapr\State\Attributes\StateStore('statestore', Consistency::StrongFirstWrite)]
class Statistics { /* ... */ }

$client->state->get('statestore', 'key', consistency: Consistency::StrongFirstWrite);
```

**`StateManager`** takes the state handler of the client, and only loads and saves objects. For single keys, use `$client->state`.
Items are read-only, so replace the value instead of changing it:

```php
// 1.x
$state = new \Dapr\State\StateManager($client);
$item = $state->load_state('statestore', 'names', default_value: []);
$item->value[] = 'Ada';
$state->save_state('statestore', $item);
$state->delete_keys('statestore', ['old-names']);
```

```php
// 2.0
$item = $client->state->get('statestore', 'names');
$client->state->save('statestore', $item->withValue([...$item->value ?? [], 'Ada']));
$client->state->delete('statestore', 'old-names');
```

- `save()`, `delete()` and `saveObject()` throw an `EtagConflict` for an outdated ETag, and another `DaprException` if the store
  rejects the write for another reason. 1.x ignored such failures.
- `saveObject()` sends the ETags from `loadObject()` once. To save the same object again, load it again first, or pass a
  last-write consistency. Otherwise it throws an `IllegalStateTransition`.
- `loadObject()` takes an object, no longer a class name.
- An item or operation without an ETag has `null` as its ETag (1.x: `''`). Without a consistency, the store decides (1.x: strong,
  last-write).
- A write with an ETag always uses first-write, because stores ignore the ETag otherwise.

**`TransactionalState`** is gone, because it lost changes inside arrays and objects without an error. Its subclass becomes a plain
class with public properties and no constructor arguments. Which call replaces `begin()` and `commit()` depends on what you need:

- **Changes that belong together:** keep the whole object under one key. This is right for most classes. A save then writes all of it
  or nothing.
- **Several keys, all or none:** `state->transaction()`, with [ETags](docs/building-blocks.md#several-keys-all-or-none) where another
  process may write the same keys.
- **One key per property, as in 1.x:** `StateManager`. It reads the keys that 1.x has written, but it does not save all or none.

```php
// 1.x
$statistics = new Statistics($client);
$statistics->begin();
$statistics->visits += 1;
$statistics->commit();
```

```php
// 2.0
$item = $client->state->get('statestore', 'statistics', as: Statistics::class);
$statistics = $item->value;
if ($statistics === null) { // the first time: read what 1.x has stored, one key per property
    $statistics = new Statistics();
    new \Dapr\State\StateManager($client->state)->loadObject($statistics);
}
$statistics->visits += 1;
$client->state->save('statestore', $item->withValue($statistics)); // one key for the whole object
```

- **Check your use of prefixes.** `begin(prefix: 'a-')` of 1.x read the keys with the prefix, but wrote to the keys without it. So
  call `loadObject()` without a prefix for values that 1.x saved this way.
- Numbers and booleans are stored as such. 1.x stored them as text (`"1"`), which `loadObject()` still reads.
- `#[StateStore]` applies to `StateManager` only. For an object under one key, pass the `consistency` to `get()`; `withValue()` keeps it.
- Do not `unset()` a property to delete its key: `saveObject()` cannot read a typed property without a value. Use `state->delete()`.

## 7. Replace `App`

`DaprAppBuilder` replaces the php-di configuration of 1.x and builds one PSR-15 handler. It answers the calls of the sidecar
and passes every other request to your own routes.

In **Symfony** and **Laravel**, use the bundle or the service provider instead of the code below. They register the
client, the handler and its routes from a configuration file: see [Symfony](docs/hosting.md#symfony) and
[Laravel](docs/hosting.md#laravel). The table below shows what to configure.

| 1.x configuration | `DaprAppBuilder` |
| --- | --- |
| `dapr.actors` | `actors(['Counter' => Counter::class])` |
| `dapr.actors.idle_timeout`, `scan_interval`, `drain_timeout`, `drain_enabled` | `actors(new ActorConfig(actors: …, idleTimeout: …, scanInterval: …, drainTimeout: …, drainEnabled: …))` |
| `dapr.actors.cache` | removed: state is always read from Dapr, because files on one host are outdated after an actor has moved |
| `dapr.actors.proxy.generation` | removed, see [step 8](#8-actors) |
| `dapr.subscriptions` and the route of the subscription | `topic($subscription, $handler)` |
| `dapr.http.middleware.request`, `dapr.http.middleware.response` | wrap the handler, see [Middleware](#middleware) |
| `dapr.serializers.custom`, `dapr.deserializers.custom` | removed, see [step 5](#5-serialization) |
| `dapr.log.level`, `dapr.logger` | `logger($logger)` with your own logger; without one, everything except debug messages goes to the error log of PHP |
| `dapr.port` | the environment variable `DAPR_HTTP_PORT` |
| a definition for `HealthCheck` | `healthCheck(new MyHealthCheck())` |

`Dapr\App`, `Dapr\DaprResponse`, `Dapr\Attributes\FromBody` and `Dapr\PubSub\Subscriptions` are removed.

### The entry script

This is an app with php-di, an actor, a subscription and its own routes. Without php-di, leave out `objectFactory()` and pass
the services that your actors need with `service()`.

```php
// 1.x
$app = \Dapr\App::create(configure: fn(\DI\ContainerBuilder $builder) => $builder->addDefinitions(__DIR__ . '/config.php'));
$app->get('/counters/{id}', fn(string $id, \Dapr\Actors\ActorProxy $proxy) => $proxy->get(ICounter::class, $id)->count());
$app->post('/orders', function (#[\Dapr\Attributes\FromBody] \Dapr\PubSub\CloudEvent $event) {
    // ...
    return ['status' => 'SUCCESS'];
});
$app->start();
```

```php
// 2.0
$container = (new \DI\ContainerBuilder())->addDefinitions(__DIR__ . '/config.php')->build();

$routes = \FastRoute\simpleDispatcher(static function (\FastRoute\RouteCollector $app): void {
    $app->get('/counters/{id}', fn(string $id, \Dapr\Actors\ActorProxy $proxy) => $proxy->get(ICounter::class, $id)->count());
});

$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->daprClient($container->get(\Dapr\Client\DaprClient::class))
    ->logger($container->get(\Psr\Log\LoggerInterface::class))
    ->objectFactory(new \Dapr\Bridge\PhpDi\PhpDiObjectFactory($container))
    ->actors(['Counter' => Counter::class])
    ->topic(
        new \Dapr\PubSub\Subscription('pubsub', 'orders', '/orders'),
        static function (\Dapr\AppCallback\TopicEvent $event) use ($container): \Dapr\AppCallback\DeliveryStatus {
            // $event->event is the CloudEvent; get services from $container
            return \Dapr\AppCallback\DeliveryStatus::Success;
        },
    )
    ->fallback(new Routes($container, $routes))
    ->build();

(new \Dapr\AppCallback\SapiEmitter())->emit($handler->handle(\GuzzleHttp\Psr7\ServerRequest::fromGlobals()));
```

The container no longer comes with definitions. These are the ones the SDK needs:

```php
// 2.0, config.php
use Dapr\Actors\ActorProxy;
use Dapr\Client\DaprClient;
use Dapr\State\StateManager;
use Psr\Log\LoggerInterface;

return [
    LoggerInterface::class => fn() => new \Monolog\Logger('app', [new \Monolog\Handler\ErrorLogHandler(level: \Monolog\Level::Warning)]),
    DaprClient::class => fn(LoggerInterface $logger) => DaprClient::create(logger: $logger),
    ActorProxy::class => fn(DaprClient $client) => new ActorProxy($client->actor),
    StateManager::class => fn(DaprClient $client) => new StateManager($client->state),
];
```

### Your own routes

Any PSR-15 handler can serve them. This one keeps the closures of 1.x, with their placeholders and injected services:

```php
// 2.0
use FastRoute\Dispatcher;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class Routes implements \Psr\Http\Server\RequestHandlerInterface
{
    public function __construct(private \DI\Container $container, private Dispatcher $dispatcher) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $route = $this->dispatcher->dispatch($request->getMethod(), $request->getUri()->getPath());
        if ($route[0] !== Dispatcher::FOUND) {
            return new Response($route[0] === Dispatcher::METHOD_NOT_ALLOWED ? 405 : 404);
        }
        $result = $this->container->call($route[1], [...$route[2], 'request' => $request]);

        return $result instanceof ResponseInterface
            ? $result
            : new Response(200, ['Content-Type' => 'application/json'], json_encode($result, JSON_THROW_ON_ERROR));
    }
}
```

What changes in the closures:

- Name a parameter `$request` to receive the request. Instead of `#[FromBody]`, decode the body yourself:
  `Line::fromArray(json_decode((string) $request->getBody(), true))`.
- Return a PSR-7 response for another status, instead of `['code' => 201, 'body' => …]`, a `DaprResponse` or the injected
  `ResponseInterface`.
- This is plain `json_encode()`, which writes a `DateTime` as an object. Format dates in `jsonSerialize()`, for example with
  `DATE_ATOM`. That format then also applies to stored state and calls.
- An exception in a route gives a response with status 500 and Dapr's error format. Catch it in `Routes` if you want another one.
- `$app->run($callback)` becomes `$container->call($callback)`.
- `App::create()` also set PHP's error level and turned warnings into responses with status 500. Configure
  `error_reporting` and `display_errors` yourself.

### Subscriptions

The handler returns a `DeliveryStatus` (`Success`, `Retry` or `Drop`) instead of an array. Returning nothing means success.
An exception still makes Dapr deliver the event again. Dapr's own envelope is checked for you: an event without `id`, `source`
or `type` is dropped.

To keep a subscription in your own router for now, declare it without a handler, `topic($subscription)`, and read the event with
`CloudEvent::parse((string) $request->getBody())`.

### Middleware

`Dapr\Middleware` is gone. The handler checks the token of the sidecar, passes trace headers on and recognizes nested actor calls
by itself. For work of your own around every request, wrap the handler:

```php
// 2.0
$app = new class($handler) implements \Psr\Http\Server\RequestHandlerInterface {
    public function __construct(private \Dapr\AppCallback\DaprAppHandler $dapr) {}

    public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
    {
        // what your request middleware did
        $response = $this->dapr->handle($request);

        return $response->withHeader('X-App', 'shop'); // what your response middleware did
    }
};
```

In Symfony and Laravel, use an event listener or the middleware of the framework.

### Responses that changed

| Request | 1.x | 2.0 |
| --- | --- | --- |
| an actor method that does not exist or is not part of the [remote interface](#8-actors) | 500, or the call succeeded | 404 |
| `GET /healthz` when the health check fails | 500 | 503 |
| a call without the right `APP_API_TOKEN` | 404 | 401 |
| `GET /healthz` without the token | 404 | 200, because Dapr sends no token there |

## 8. Actors

```php
// 1.x
#[\Dapr\Actors\Attributes\DaprType('Counter')]
interface ICounter
{
    public function increment(int $amount): void;
}

#[\Dapr\Actors\Attributes\DaprType('Counter')]
class Counter extends \Dapr\Actors\Actor implements ICounter { /* ... */ }

$app->run(fn(\Dapr\Actors\ActorProxy $proxy) => $proxy->get(ICounter::class, $id)->increment(1));
```

```php
// 2.0
#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter
{
    public function increment(int $amount): void;

    public function save(int $step): void; // called by a timer
}

class Counter extends \Dapr\Actors\Actor implements ICounter { /* ... */ }

$builder->actors(['Counter' => Counter::class]);
new \Dapr\Actors\ActorProxy($client->actor)->get(ICounter::class, $id)->increment(1);
```

1. **Remove `#[DaprType]`.** The type is the key in `actors()`. `ActorProxy::get()` derives it from the interface: `ICounter`
   and `CounterInterface` give `Counter`. Pass any other type as the third argument.
2. **Mark the interface with `#[ActorInterface]`** and add the methods that your timers call. Dapr can call only the methods of a
   marked interface; 1.x offered every public method. `remind()`, `onActivation()` and `onDeactivation()` do not belong
   there. A method has at most one parameter. `getTimer()`, `listTimers()` and `listReminders()` are names of the SDK now.
3. **Drop the client argument** of `createReminder()`, `getReminder()`, `deleteReminder()`, `createTimer()` and
   `deleteTimer()`, and the client in the constructor if it served only this purpose. The actor has its own.
4. **Drop the check of their result.** They return nothing and throw a `DaprException` on failure. `getReminder()` returns `null` when
   there is no such reminder.
5. **Make `onActivation()` safe to repeat.** By default an actor lives for one call, so that several PHP processes can serve it,
   and `onActivation()` runs before each one, including reminders, timers and deactivation. Creating a timer or reminder
   again resets it, and one that you deleted comes back with the next call. It is best to create it in the method that needs
   it. If it belongs to every activation, check first, which costs a request to the sidecar:

   ```php
   // 2.0
   class Counter extends \Dapr\Actors\Actor implements ICounter
   {
       public function onActivation(): void
       {
           if ($this->getTimer('autosave') === null) {
               $this->createTimer(new \Dapr\Actors\Timer(
                   name: 'autosave',
                   dueTime: new \DateInterval('PT30S'),
                   period: new \DateInterval('PT30S'),
                   callback: 'save',
                   data: 1,
               ));
           }
       }
   }
   ```

6. **Accept the data of old reminders.** Dapr keeps reminders across deployments. The data of those that 1.x created is
   JSON text, while 2.0 delivers the value itself. Until the old ones are gone:
   `$data = is_string($reminder->data) ? json_decode($reminder->data, true) : $reminder->data;`

### State of actors

`ActorState` is gone. A state is an object of an ordinary class, which the actor asks for:

```php
// 1.x
class CartState extends \Dapr\Actors\ActorState
{
    public array $items = [];
    public ?string $coupon = null;
}

class Cart extends \Dapr\Actors\Actor implements ICart
{
    public function __construct(string $id, private CartState $state)
    {
        parent::__construct($id);
    }

    public function add(string $item): void
    {
        $this->state->items = [...$this->state->items, $item];
        $this->state->save_state();
    }
}
```

```php
// 2.0
class CartState
{
    public array $items = [];
    public ?string $coupon = null;
}

class Cart extends \Dapr\Actors\Actor implements ICart
{
    public function add(string $item): void
    {
        $this->state(CartState::class)->items[] = $item;
        $this->saveState(); // only to save before the call returns
    }
}
```

The stored data stays as it is: the keys and their JSON are the same. In your code:

1. **Remove `extends ActorState`** and the constructor of the state class. Give every property its default, for example
   `public ?string $coupon = null;`. Without one, 1.x returned `null`, and 2.0 throws until the property has a value.
2. **Remove the state from the constructor of the actor**, and replace `$this->state->` by `$this->state(CartState::class)->`. An actor
   can use several classes, but no two with the same property.
3. **Replace** `$this->state->save_state()` by `$this->saveState()`, and `$this->state->roll_back()` by `$this->rollBack()`.
4. **Rename** methods of your actors that are called `state()`, `saveState()` or `rollBack()`: these names belong to the SDK now.
5. **Check the types of the properties** against real data. 1.x did not check them, so an `int` property may have stored `"many"`. Now
   every call that loads this class fails, and the log names the property.

What behaves differently:

| 1.x | 2.0 |
| --- | --- |
| A change inside an array or object, such as `$state->items[] = $item`, was lost. | It is saved. So is one that was not meant for the store, such as `$state->due->modify('+30 days')`. |
| Each property was read when it was used. | All properties of a class are read at once. If a state is large and most calls need little of it, [split it into several classes](docs/actors.md#large-state). The keys stay the same. |
| Every assignment was written. | Only values that have changed are written. |
| After `unset($state->count)`, reading the property gave the value that was still stored. | It throws until the deletion is saved. After that, the property has its default. |
| Assigning a property that the class does not declare, for example because of a typing error, threw an exception. | PHP only reports a deprecation, and the value is not saved. |

Properties that are `readonly` or have hooks are refused, except those that only compute a value from others. As in all of 2.0, an `array` property holds decoded JSON after loading.
Dapr shortens long fractions, so store decimals as strings.

If an actor method throws, all its unsaved changes are rolled back, including those of nested calls in the same PHP process.

### Proxies and other parts

**Proxies.** The four proxy modes, their classes in `Dapr\Actors\Generators` and scripts that compile proxies are gone. The SDK writes
each proxy class to a file once. See [Generated proxy classes](docs/actors.md#generated-proxy-classes) for the folder.

**Rarely used parts.**

| 1.x | 2.0 |
| --- | --- |
| `ActorRuntime`: `resolve_actor()`, `do_method()`, `deactivate_actor()` | internal; call the actor through a proxy, or send a request to the handler in a test |
| `$reference->bind($interface, $factory)` | `$proxy->get($interface, $reference->id, $reference->actorType)` |
| `Reminder::from_api()`; `to_array()` of `Reminder` and `Timer` | internal; `jsonSerialize()` |
| the getters of `ActorConfig` | internal |
| `new ActorConfig(actor_name_to_type: …)` | `new ActorConfig(actors: …)`; the keys are the actor types |
| `$reference->get_actor_id()`, `get_actor_type()` | `$reference->id`, `$reference->actorType` |
| `#[Get]`, `#[Post]`, `#[Put]`, `#[Delete]` on a method | remove them; Dapr does not pass the HTTP method on to the actor |
| `FileCache`, `MemoryCache`, `CacheInterface` and `KeyNotFound` in `Dapr\Actors\Internal\Caches` | removed |

## 9. Pub/sub

A `CloudEvent` gets its attributes in the constructor and cannot be changed afterwards. It rejects an empty `id`, `source` or
`type`:

```php
// 1.x
$event = new \Dapr\PubSub\CloudEvent();
$event->id = 'order-1';
$event->source = 'shop';
$event->type = 'order.placed';
$event->data_content_type = 'application/json';
$event->data = ['id' => 1];
$published = (new \Dapr\PubSub\Topic('pubsub', 'orders', $client))->publish($event);
```

```php
// 2.0
$event = new \Dapr\PubSub\CloudEvent(
    id: 'order-1',
    source: 'shop',
    type: 'order.placed',
    data: ['id' => 1],
    dataContentType: 'application/json',
);
$client->pubsub->publish('pubsub', 'orders', $event); // throws a DaprException on failure
```

| 1.x | 2.0 |
| --- | --- |
| `$data_content_type`, `$trace_id`, `$pubsub_name` | `$dataContentType`, `$traceId`, `$pubsubName` |
| `$time`, a `DateTime` | a `DateTimeImmutable` |
| `$spec_version` | removed; always `1.0` |
| `to_array()`, `to_json()` | `jsonSerialize()`, `json_encode($event)` |
| `validate()` | removed; an event is always valid |
| `Dapr\PubSub\Publish`, `Dapr\PubSub\Topic` | `$client->pubsub->publish($pubsubName, $topicName, $event)` |

- `pubsub->publish()` sends a `CloudEvent` as it is. The `publishEvent()` of 1.x sent it as plain data, and Dapr wrapped it into a second
  event. If a subscriber reads the inner event from `data`, change it to read the event itself.
- A string with a content type other than JSON is sent unchanged. 1.x encoded it as JSON, in quotation marks.

## 10. Tests

`Dapr\Mocks\TestClient` is replaced by `Dapr\Testing\FakeSidecar`, a sidecar in memory that needs no container. It simulates state and
publishing, and you define the other answers:

```php
// 2.0
$sidecar = new \Dapr\Testing\FakeSidecar();
$sidecar->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x']);

(new Checkout($sidecar->client()))->placeOrder('book');

self::assertCount(1, $sidecar->published('orders'));
```

To test an actor on its own, create it and connect it to the fake sidecar, which keeps its state. For timers and reminders, set the
answers:

```php
// 2.0
$cart = new Cart('1');
$cart->init($sidecar->client()->actor, new \Dapr\Actors\ActorReference('1', 'Cart'));

$sidecar->respond('GET', '/v1.0/actors/Cart/1/timers/autosave', new \GuzzleHttp\Psr7\Response(204)); // there is no such timer
$sidecar->respond('POST', '/v1.0/actors/Cart/1/timers/autosave', new \GuzzleHttp\Psr7\Response(204)); // it can be created
```

See [Testing](docs/testing.md#actors), also for how to check what an actor saves.

## 11. Other classes

Value objects such as `StateItem`, `Subscription`, `Reminder` and `Timer` are final and
read-only: create a new object instead of changing one. The parts of the client and `ActorProxy` are final: use `FakeSidecar` instead
of mocks in your tests, see [step 10](#10-tests). Most exceptions are final too, so wrap
them instead of extending them. You can still extend `Actor` and `HealthCheck`.

Not everything that you can call is covered by semantic versioning: see [API stability](docs/client.md#api-stability).

These classes are gone as well:

| 1.x | 2.0 |
| --- | --- |
| `Dapr\Client\DaprClientBuilder` | `DaprClient::create()` |
| `Dapr\SecretManager` | `$client->secret` |
| `Dapr\Client\BindingRequest`, `BindingResponse::$request` | the arguments of `binding->send()` |
| `Dapr\Client\UpsertTransactionRequest`, `DeleteTransactionRequest` | `StateTransactionRequest::upsert()` and `::delete()` |
| `Dapr\Client\AppId` | a string; `'app.namespace'` for an app in another namespace |
| `Dapr\State\TransactionalState`, `TransactionalStateOld` | see [step 6](#6-state) |
| `Dapr\State\StateManagerOld` | `StateManager` |
| `get_consistency()`, `get_concurrency()` of the consistency classes | no replacement; pass the enum on |
| `Tracing::$trace_parent`, `$trace_state` | read the headers `traceparent` and `tracestate` of the request |
| `ActorToken::$token` | no replacement; the SDK passes the token on by itself |
| the traits `Dapr\Client\Http…Trait` and `PromiseHandlingTrait`, `Dapr\State\FileWriter` | no replacement; they were internal |

## From a preview of 2.0

Version 1.x has no workflows, so skip this unless you used workflows of a 2.0 preview. A workflow function no longer uses `yield`:

| Preview | 2.0 |
| --- | --- |
| `$receipt = yield $ctx->callActivity('Charge', $order);` | `$receipt = $ctx->callActivity('Charge', $order)->await();` |
| `$receipt = yield from $ctx->callActivity('Charge', $order)->await();` | the same without `yield from` |
| `$results = yield $ctx->whenAll($tasks);` | `$results = $ctx->whenAll($tasks)->await();` |
| the return type `\Generator` | the type that the function returns, such as `string` |

- **Registration refuses a workflow function that still uses `yield`.** It finds two cases only when an
  instance runs: a service whose ID is not its class name, and a function that returns the generator of another one. These
  instances wait with the status `Stalled`, and continue once you deploy the corrected code.
- **Check the functions that a workflow calls yourself.** One that still uses `yield` does nothing, without an error, so search your workflow code with `grep -rnw yield`.
- **Running instances continue.** What Dapr has recorded stays valid.
- **`finally` blocks run in full** at the end of each turn that waits in the `try`; with `yield` they stopped at the first one.
  Read [Cleaning up with `finally`](docs/workflows.md#cleaning-up-with-finally) if your workflows have any.

## Before you deploy

- [ ] The `grep` of step 2 finds nothing.
- [ ] `grep -rnE 'Dapr\\(App\b|DaprClient|Serialization|Deserialization|consistency|exceptions|Mocks)' .` finds nothing outside
      `vendor` and `rector.php`.
- [ ] Every actor interface is marked with `#[ActorInterface]` and contains the methods that timers call.
- [ ] `onActivation()` creates no timer or reminder without checking for it first, and none that another method deletes.
- [ ] `remind()` accepts the data of reminders that 1.x created.
- [ ] Classes that 1.x stored can be read: load real data of every type once.
- [ ] Monitoring and callers expect the [new status codes](#responses-that-changed).
- [ ] The app was tested with Dapr 1.19.
