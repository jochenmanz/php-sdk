# Actors

An actor has an interface that callers use (put it in a package both sides share), a class that extends
`AbstractActor` and implements it, and a type name you register it under.

## Upgrading actor registrations

Add `#[\Dapr\Actors\Attributes\ActorInterface]` to each interface that describes your hosted actor’s remote API.
If callers previously invoked public methods directly, declare those methods on an interface and have the registered actor
class implement it. Include timer callback methods. The runtime resolves method and timer names case-insensitively and
returns `404 ERR_ACTOR_NOT_FOUND` for names outside the interface. An actor with no marked interface can still receive
dedicated lifecycle and reminder callbacks.

A marked interface exposes the instance methods it declares and inherits, with SDK and magic methods reserved.
Review inherited methods when marking an interface. The rule applies to builder registrations, direct
`ActorConfig` registrations, and Laravel and Symfony actor configuration. Factories must return instances of the
registered class. Subclass overrides run for methods exposed by the registered class.

If a custom `ActorConfig` remaps a type to a different class while an activation is live, regular callbacks return
`404 ERR_ACTOR_NOT_FOUND` for that activation. Keep the type registered and deactivate the old instance. The next
call activates the newly registered class. Include both classes in the original `ActorConfig` map when they require
SDK-managed constructor state. Withdrawing a type still causes callbacks to return 404.

Proxy generation and framework cache warmers accept client interfaces as before. A client using an unmarked interface
or calling by name still needs the hosting actor to expose the method.

Actor client operations reject empty path segments and the exact segments `.` and `..` with
`InvalidArgumentException`. Identifiers such as `...` are accepted.

```php
<?php
/**
 * Actor that keeps a count
 */
#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter {
    /**
     * Increment a counter
     */
    public function increment(int $amount): void;
}
```

Implement it, declare its state, and register the type:

```php
<?php

class CountState extends \Dapr\Actors\ActorState {
    public int $count = 0;
}

class Counter extends \Dapr\Actors\AbstractActor implements ICounter {
    /**
     * Initialize the class
     */
    public function __construct(string $id, private CountState $state) {
        parent::__construct($id);
    }

    /**
     * Increment the count by 1
     */
    public function increment(int $amount): void {
        $this->state->count += $amount;
    }
}

// register the actor with the handler that serves the sidecar's actor callbacks
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->actors(['Counter' => Counter::class])
    ->build();
```

See [Hosting the app callbacks](hosting.md#hosting-the-app-callbacks) for mounting `$handler`.

Every constructor parameter typed with an `ActorState` subclass receives that actor's state; use one class per
parameter. Changes made during a method call are saved in one transaction when the call returns, and discarded when it
throws. A key the store does not hold reads as the property's declared default, or `null` without one. After
`unset($this->state->count)`, the key reads the same way for the rest of the call. `isset()` still returns
`true` when the declared default is non-null, such as the example's `0`. The delete is saved with the other
changes. Assigning the key again replaces the delete. `AbstractActor` provides the ID, timers and reminders
(`createTimer()`, `createReminder()`, ...) and empty
`onActivation()`, `onDeactivation()` and `remind()` hooks; a class can instead implement the `Actor` interface with
`ActorTrait`. The runtime sets up these timer and reminder helpers before `onActivation()` runs. They address the
actor by the type and ID the sidecar called, so a class registered under several types sets its timers and reminders
on the right one. When your object factory already called `init()` with its own `ActorHandler`, the runtime keeps
that handler and only sets the type and ID, also when it was built without an `ActorHandler` of its own. Each live
activation owns one fresh `Actor` instance, so its helpers stay bound to that activation's type and ID for its entire
lifetime. An actor that declares its own `init()`, even one that keeps the trait's method under another name, sets up
its helpers itself or through its factory: the runtime calls neither method.

## Building actors without a container

The actor runtime creates actors, their state objects and the cache through `Dapr\Actors\ObjectFactory`. The core
default, `ConstructorObjectFactory`, calls constructors directly, so it needs no container. It fills each constructor
parameter from the runtime arguments (the state objects and `id`), then from the services you register by class or
interface name, then from the parameter's default value. It does not autowire recursively.

```php
<?php

$factory = new \Dapr\Actors\ConstructorObjectFactory([
    \Dapr\Client\Handlers\ActorHandler::class => $actorHandler,
    \Psr\Log\LoggerInterface::class => $logger, // needed by every ActorState
    Mailer::class => $mailer, // an extra service that your actor or state type-hints
]);
$config = new \Dapr\Actors\ActorConfig(['Counter' => Counter::class]);
$runtime = new \Dapr\Actors\ActorRuntime(
    $config,
    new \Dapr\Actors\ActorStateManager($config, $factory, $logger),
    $factory,
    $logger,
    $actorHandler, // serves the timer and reminder helpers the factory left unbound; without it they stay unbound
);
```

Hosts with a container bind `ObjectFactory` to an adapter, so actors can type-hint their own services:

| Host | Adapter | How actor dependencies resolve |
| --- | --- | --- |
| php-di | `Dapr\Bridge\PhpDi\PhpDiObjectFactory` | php-di autowires the actor, state and cache classes. |
| Laravel (`DaprServiceProvider`) | `Dapr\Bridge\Laravel\LaravelObjectFactory` | The Laravel container autowires them. |
| Symfony (`DaprBundle`) | `Dapr\Bridge\Psr11\Psr11ObjectFactory` | The SDK builds them. A service locator supplies their type-hinted services, including private ones. |

On Symfony, a runtime-built object cannot be a service, so actor and state constructors may only type-hint classes or
interfaces that exist as services, plus the runtime arguments. Scalar parameters need a default value.

## Actor activation lifetime

`MemoryCache` keeps state local to each activation by default. Dapr remains the source of durable actor state. To
opt into `FileCache`, configure `cacheClass` on `ActorConfig` or `dapr.actors_config.cache_class` in a framework and
give that application its own private PHP temporary directory (`sys_temp_dir` or `TMPDIR`).

An `ActorRuntime` retains each activated actor and its state until deactivation
or a failed turn. Keep the runtime alive across requests in a long-lived worker
to preserve activation-local fields. A fresh runtime (including ordinary
per-request PHP) creates a fresh local activation; hooks must therefore be
idempotent across process restarts and must not promise a once-only external
side effect over the distributed actor's lifetime.

Each live activation requires one fresh `Actor` instance. If an `ObjectFactory` or DI container returns an instance
that is already held by another live activation (including one whose cache is still being cleared), the new activation
fails with `404 ERR_ACTOR_NOT_FOUND` while the existing activation keeps its instance and cache. Sequential reuse of
an instance after its prior activation finished clearing, or cloning a prototype instance, is allowed.

`ActorRuntime::deactivateActor($actor)` on an instance the runtime holds runs as a turn under the type and ID the
sidecar activated it with, whatever `getType()` and `getId()` answer. `onDeactivation()` runs at most once per
activation generation, and any state writes made inside `onDeactivation()` commit when the outermost turn leaves before
the cache is cleared. The deactivate callback (`DELETE /actors/{type}/{id}`) also goes through `deactivateActor()`, so
a host can override it in an `ActorRuntime` subclass; the base method still deactivates the type and ID the sidecar
addressed, such as `007` for an actor whose `getId()` answers `7`. Called from `onActivation()`, it addresses the type
and ID being activated, which refuses it with `ActorBusy`, failing the activation. When a turn runs on the activation
while `onDeactivation()` waits on a Fiber, the activation commits and clears its cache once the outermost turn ends.

For an instance the runtime does not hold, `deactivateActor($actor, $actorType)` targets the given type (or else the
declared type) and the instance's ID. When that key is vacant, `deactivateActor()` holds the key while
`onDeactivation()` and cache clearing run, refusing concurrent turns, activations, and deactivations on that key with
`Dapr\Exceptions\Http\ActorBusy` (`503` on callbacks). When another instance is live on that key, `onDeactivation()`
runs on the unheld instance while the live activation and its cache are kept (and if the key is currently activating
and fails, the deferred cache clear runs once). If an activation claims the instance while `deactivateActor()` asks it
for its ID and type, that activation is deactivated, or refuses the call, as if it had held the instance from the
start.

Turns that begin while another turn on the same activation runs, such as reentrant calls, nest in it, and the
outermost turn commits. Once the outermost turn returned or threw, it commits or rolls back and keeps or drops the
activation. A turn or deactivation on that key that begins while the actor is activating, rolling back a failed nested
turn, committing or rolling back the outermost turn, clearing its cache, or evicting a vacant key is refused before it
runs. `resolveActor()` and direct `deactivateActor()` calls throw `Dapr\Exceptions\Http\ActorBusy`, and the actor
callback answers `503` with `ERR_ACTOR_BUSY`. The refused call changed nothing, so retry it. Once the exclusive phase
ended, the retry runs on the same activation, or on a fresh one when that turn deactivated the actor or failed. Other
actors and other IDs are not affected. The runtime does not queue the call: a synchronous PHP call cannot wait for a
Fiber that its host runs.

Both `503 ERR_ACTOR_BUSY` and `404 ERR_ACTOR_NOT_FOUND` are returned only when the callback's own call was refused or
not found (lookup, registration, invalid key, method outside the remote interface, or activation failure) before the turn ran. An
uncaught `ActorBusy` or `NotFound` escaping a turn (such as from calling a busy or unregistered peer actor) fails the
callback with `500 ERR_CALLBACK_FAILED`, because the turn may have changed something already. The same applies to an
`ActorBusy` or `NotFound` raised for another reference in an `ActorRuntime` subclass's `resolveActor()` override, or
when the override passes the base its own wrapper of the call. An `ActorBusy` thrown from `onActivation()` fails the
activation, which answers `404 ERR_ACTOR_NOT_FOUND`. Diagnostic logging failures never alter state ownership, cleanup,
or HTTP status codes.

When a commit fails, when post-commit cache clearing fails (the commit stands and the failure propagates as
`500 ERR_CALLBACK_FAILED`), or when a suspended Fiber is destroyed mid-operation, the key is marked dirty so the next
activation clears stale cache before reading state.

## Calling an Actor

Describe the actor's methods in an interface, and ask `ActorProxy` for a client of it. The proxy implements that
interface, so it can be passed to anything that type-hints `ICounter`; each call goes through the sidecar to the actor
with that ID:

```php
<?php
use Dapr\Actors\ActorProxy;

#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter
{
    public function increment(int $amount): void;

    public function get(): int;
}

$counter = new ActorProxy($client->actor)->get(ICounter::class, $actorId); // type 'Counter', from the interface name
$counter->increment(5);
$total = $counter->get();
```

A method without parameters is called with `GET`, one with a parameter with `POST`; mark a method `#[Post]`,
`#[Put]` or `#[Delete]` (`Dapr\Actors\Attributes`) to choose. Actor methods take at most one argument. The return
value is hydrated into the declared return type.

The proxy is an instance of a class generated once per interface. It is a plain PHP file in a cache directory, loaded
with `require`, so opcache compiles it once like the rest of your code; nothing is `eval`'d. Without a framework the
files go to a private directory for the current operating-system user. To choose a cache directory, pass it as the
third argument:
`new ActorProxy($client->actor, $logger, __DIR__ . '/var/cache/dapr-proxies')`.

With a framework, inject `ActorProxy` like any service. The Symfony bundle keeps the files in
`%kernel.cache_dir%/dapr/proxies` and generates the interfaces you list under `dapr.actor_proxies` during
`cache:warmup`. The Laravel provider uses `storage/framework/cache/dapr-proxies` (`dapr.actor_proxy_cache_dir`) and
generates `dapr.actor_proxies` with `php artisan dapr:proxies`, which `php artisan optimize` runs. Proxies that were
not generated ahead of time are written on first use, so a read-only deployment should list its interfaces. The
cache must be owned by the PHP process user or root. Group-writable and world-writable cache files and symlinked
cache paths are rejected.

You can also call a remote method by name with the actor client:

```php
$client->actor->invokeActorMethod(
    httpMethod: 'POST',
    actor: new \Dapr\Actors\ActorReference(id: 'id', actorType: 'Counter'),
    method: 'increment',
    parameter: 1,
);
```

## Actor Limitations

1. Reentrancy is off by default. Enable it with a `ReentrantConfig` in the `ActorConfig` (or the `reentrancy` option
   of the Symfony and Laravel configuration).
2. By design, static functions don't work.
3. There's overhead cost in calling "getter" functions.

More detail here: https://docs.dapr.io/developing-applications/building-blocks/actors/actors-overview/
