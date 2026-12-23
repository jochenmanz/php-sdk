# Actors

An actor has an interface that callers use (shared between caller and host), a class extending `AbstractActor` that
implements it, and a type name registered with the host.

## The remote interface

Mark each interface describing a hosted actor's remote API with `#[\Dapr\Actors\Attributes\ActorInterface]`. Declare
every method that remote callers or timers invoke on a marked interface and implement it on the registered actor class.
The runtime resolves method and timer names case-insensitively and returns `404 ERR_ACTOR_NOT_FOUND` for anything
outside a marked interface. Dedicated lifecycle (`onActivation`, `onDeactivation`) and reminder (`remind`) callbacks work
even without a marked interface.

A marked interface exposes the instance methods it declares and inherits (SDK and magic methods remain reserved), across
`DaprAppBuilder`, `ActorConfig`, Symfony and Laravel registrations. Proxy generation accepts any client interface, but
the hosting actor must still expose the called method on a marked interface. Actor client calls reject empty path
segments and the exact segments `.` and `..` with `InvalidArgumentException`.

```php
#[\Dapr\Actors\Attributes\ActorInterface]
interface ICounter
{
    public function increment(int $amount): void;

    public function get(): int;

    public function flushEveryFiveMinutes(): void;

    public function flush(): void; // timer callbacks must also be on a marked interface
}
```

Implement it, declare its state, and register the type:

```php
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorState;
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;

class CountState extends ActorState
{
    public int $count = 0;
}

class Counter extends AbstractActor implements ICounter
{
    public function __construct(string $id, private CountState $state)
    {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'Counter';
    }

    public function increment(int $amount): void
    {
        $this->state->count += $amount;
    }

    public function get(): int
    {
        return $this->state->count;
    }

    public function flush(): void
    {
        $this->state->count = 0;
    }

    public function flushEveryFiveMinutes(): void
    {
        // Registering a timer again starts it over, so do it in a method of its own, not in onActivation()
        $this->createTimer(new Timer('auto-flush', new DateInterval('PT5M'), new DateInterval('PT5M'), 'flush'));
    }

    public function remind(string $name, Reminder $data): void
    {
        // Called when a persisted reminder fires.
    }
}

$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->build();
```

See [Hosting the app callbacks](hosting.md#hosting-the-app-callbacks) for mounting `$handler`.

## State, timers, reminders and lifecycle

- **State:** Every constructor parameter typed with an `ActorState` subclass receives that actor's state (one distinct
  `ActorState` subclass per parameter). Declare property defaults on the class rather than assigning them in the
  constructor. Changes made during a turn commit in one transaction when the outermost turn returns and roll back when
  it throws. Unset keys read as their declared default (or `null` without one) for the rest of the turn (so `isset()`
  still returns `true` when the declared default is non-null, such as `0`), and the delete commits with the other
  changes unless reassigned. Only public instance properties are state: the runtime never loads or saves a private,
  protected or static one.
  Assign a whole value to save it. A change inside a value is not noticed: `$this->state->items[] = $item` changes
  nothing (PHP raises "Indirect modification of overloaded property"), and changing a property of an object the state
  holds is not saved. Read, change and assign instead: `$items = $this->state->items; $items[] = $item;
  $this->state->items = $items;`.
- **Timers and reminders:** `AbstractActor` (or implementing `Actor` with `ActorTrait`) provides `createTimer()`,
  `deleteTimer()`, `createReminder()`, `getReminder()`, and `deleteReminder()`, plus `onActivation()`,
  `onDeactivation()`, and `remind()` hooks. `createTimer()`, `deleteTimer()`, `createReminder()` and `deleteReminder()`
  return `void` and throw a `DaprException` unless the sidecar answers `204`; inside `Concurrent::all()` they suspend
  the calling task. Timers are ephemeral and invoke a method on a marked interface; reminders
  are persisted by Dapr and invoke `remind()`. `Reminder::$dueTime` is always an interval: for a reminder that another SDK
  registered for a point in time, it is the time left until then, zero once it has passed. The runtime binds these helpers to the activation's type and ID before
  `onActivation()` runs (unless the actor overrides `init()`).
- **Actor configuration:** Pass `ActorConfig` to configure the constructor parameters `idleTimeout`, `scanInterval`,
  `drainTimeout`, `drainEnabled`, `remindersStoragePartitions`, `keepActive`, `cacheClass` (`MemoryCache` by default, or, without reentrancy, `FileCache`
  with a private `sys_temp_dir`/`TMPDIR`), and `reentrantConfig` (`ReentrantConfig`). The Symfony `actors_config` and
  Laravel `dapr.actors_config` keys are snake_case: `idle_timeout`, `scan_interval`, `drain_timeout`, `drain_enabled`,
  `reminders_storage_partitions`, `keep_active`, `cache_class`, and `reentrancy` (`enabled`, `max_stack_depth`).

## Building actors without a container

`ActorRuntime` creates actors, their state objects and their cache through `Dapr\Actors\ObjectFactory`. The default
`ConstructorObjectFactory` fills constructor parameters from runtime arguments (`id` and state objects), registered
services, and parameter defaults without recursive autowiring:

```php
$factory = new \Dapr\Actors\ConstructorObjectFactory([
    \Dapr\Client\Handlers\ActorHandler::class => $actorHandler,
    \Psr\Log\LoggerInterface::class => $logger, // needed by every ActorState
    Mailer::class => $mailer, // extra service type-hinted by your actor or state
]);
$config = new \Dapr\Actors\ActorConfig(['Counter' => Counter::class]);
$runtime = new \Dapr\Actors\ActorRuntime(
    $config,
    new \Dapr\Actors\ActorStateManager($config, $factory, $logger),
    $factory,
    $logger,
    $actorHandler, // binds timer/reminder helpers when the factory does not call init()
);
```

Hosts with a container bind `ObjectFactory` to an adapter so actors can type-hint their services:

| Host | Adapter | How actor dependencies resolve |
| --- | --- | --- |
| php-di | `Dapr\Bridge\PhpDi\PhpDiObjectFactory` | php-di autowires the actor, state and cache classes. |
| Laravel (`DaprServiceProvider`) | `Dapr\Bridge\Laravel\LaravelObjectFactory` | The Laravel container autowires them. |
| Symfony (`DaprBundle`) | `Dapr\Bridge\Psr11\Psr11ObjectFactory` | The SDK builds them; a service locator supplies type-hinted services (including private ones). |

On Symfony, runtime-built actor and state classes must not be registered as normal services; their constructors may
type-hint services plus runtime arguments, and scalar parameters need default values.

## Activation lifetime and concurrency

- **Lifetime:** An actor is activated for a turn and leaves memory when the outermost turn ends, so any number of PHP
  processes can serve it, each reading the state that the last turn committed. `onActivation()` therefore runs before
  every outermost turn; keep it idempotent. `onDeactivation()` runs when the sidecar deactivates the actor.
- **Reentrant calls in other processes:** Nested turns share state only inside one PHP process. When a reentrant call is
  served by another one, it commits first, and the outer turn does not see it: values it has read stay as they were, and
  a value it derives from them overwrites the reentrant call's. An assignment does not help: it is only sent when the
  outermost turn ends. Before a call that can come back to the same actor, either leave the shared state alone until the
  call has returned, or commit your changes with `$this->state->saveState()`. Such an early commit stays when the turn
  throws later.
- **Keeping actors in memory:** `ActorConfig(keepActive: true)` keeps activated actors and their state until
  deactivation or a failed turn. Use it only when a single long-running process serves the app: several would each work on
  their own copy.
- **One instance per activation:** Each live activation owns a fresh `Actor` instance. Factories must return a fresh
  instance of the registered class (returning an instance already held by another live activation fails activation with
  `404 ERR_ACTOR_NOT_FOUND`).
- **Reentrancy and busy turns:** Reentrant turns on the same activation nest and commit when the outermost turn
  finishes. Concurrent turns or deactivations arriving while the key is in an exclusive transition (activating,
  committing, rolling back, clearing cache, or evicting) are rejected before running with `ActorBusy` (`503
  ERR_ACTOR_BUSY`) so the sidecar can retry cleanly.
- **Error attribution:** `404 ERR_ACTOR_NOT_FOUND` and `503 ERR_ACTOR_BUSY` are returned only when the incoming callback
  itself could not be resolved or admitted before running. Uncaught exceptions escaping a running turn (including
  `ActorBusy`, `NotFound` or any other `HttpException` of the actor's own) return `500 ERR_CALLBACK_FAILED`. If a commit or post-commit
  cache clear fails, the key is marked dirty so the next activation clears stale cache before reading state.

## Calling an Actor

Ask `ActorProxy` for a typed client implementing the actor's interface; every call routes through the sidecar to the
given actor ID:

```php
use Dapr\Actors\ActorProxy;

$counter = new ActorProxy($client->actor)->get(ICounter::class, $actorId); // type 'Counter', derived from interface name
$counter->increment(5);
$total = $counter->get();
```

A method without parameters uses `GET`, and one with a parameter uses `POST`; mark methods `#[Get]`, `#[Post]`, `#[Put]`
or `#[Delete]` (`Dapr\Actors\Attributes`) to override. Actor methods accept at most one argument, and return values are
hydrated into the declared return type. `GET` and `DELETE` carry no body: calling a `#[Get]` or `#[Delete]` method with
an argument throws `InvalidArgumentException` instead of dropping the argument, so give a method that takes a parameter
`#[Post]` or `#[Put]`.

Registration rejects what the runtime could never serve, so these fail when `ActorConfig` is built rather than on the
first call: an interface or a name that is not a class, a class that does not implement `Dapr\Actors\Actor`, an abstract
class, and a remote method that declares more than one parameter (optional extra parameters count too, such as
`?string $fallback = null`).

Each proxy class is generated once per interface into a plain PHP file and loaded with `require` (opcache-friendly, no
`eval`). Without a framework, files go to a private per-user directory, or a custom directory passed as the third
argument: `new ActorProxy($client->actor, $logger, __DIR__ . '/var/cache/dapr-proxies')`.

With a framework, inject `ActorProxy` as a service:

- **Symfony:** Writes proxies to `%kernel.cache_dir%/dapr/proxies` and pre-generates `dapr.actor_proxies` on
  `cache:warmup`.
- **Laravel:** Writes proxies to `storage/framework/cache/dapr-proxies` (`dapr.actor_proxy_cache_dir`) and pre-generates
  `dapr.actor_proxies` via `php artisan dapr:proxies` (also run by `php artisan optimize`).

PHP runs what is in these files, so the SDK never loads one that somebody else could have written: from a directory or
file that belongs to another user than the PHP user or root, that its group or others may write to, or behind a symlink.
It then uses the private per-user directory instead, and the warm-up commands warn that they generated nothing. For
deployments without any writable directory, list the interfaces in `actor_proxies` and watch for that warning.

You can also invoke an actor method by name without a proxy:

```php
$client->actor->invokeActorMethod(
    httpMethod: 'POST',
    actor: new \Dapr\Actors\ActorReference(id: 'id', actorType: 'Counter'),
    method: 'increment',
    parameter: 1,
);
```

## Actor limitations

1. Reentrancy is disabled by default; enable it via `ReentrantConfig` in `ActorConfig` (or `actors_config.reentrancy` in
   Symfony/Laravel).
2. Static methods cannot be invoked remotely.
3. Every remote method call incurs a sidecar round-trip; batch state reads rather than calling fine-grained getters in a
   loop.

See the [Dapr Actors overview](https://docs.dapr.io/developing-applications/building-blocks/actors/actors-overview/) for
runtime details.
