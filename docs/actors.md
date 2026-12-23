# Actors

An actor has an interface that callers use (shared between caller and host), a class extending `AbstractActor` that
implements it, and a type name registered with the host.

## The remote interface

Mark each interface describing a hosted actor's remote API with `#[\Dapr\Actors\Attributes\ActorInterface]`. Declare
every method that remote callers or timers invoke on a marked interface and implement it on the registered actor class.
The runtime resolves method and timer names case-insensitively and returns `404 ERR_ACTOR_NOT_FOUND` for anything
outside a marked interface. Dedicated lifecycle (`onActivation`, `onDeactivation`) and reminder (`remind`) callbacks work
even without a marked interface.

A marked interface exposes the instance methods it declares and inherits (magic methods and the SDK's own, such as
`createTimer()`, `getTimer()`, `listTimers()` and `listReminders()`, remain reserved), across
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
        // Registering a timer again resets it, so do this in a dedicated method, not in onActivation()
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
  Assign a whole value to persist it. In-place mutations are not detected: `$this->state->items[] = $item` has no
  effect (PHP raises "Indirect modification of overloaded property"), and mutating a property on an object held in
  state is not saved. Read, modify, and reassign instead: `$items = $this->state->items; $items[] = $item;
  $this->state->items = $items;`.
- **Timers and reminders:** `AbstractActor` (or implementing `Actor` with `ActorTrait`) provides `createTimer()`,
  `getTimer()`, `listTimers()`, `deleteTimer()`, and the same four for reminders, plus `onActivation()`,
  `onDeactivation()`, and `remind()` hooks. `createTimer()`, `deleteTimer()`, `createReminder()` and `deleteReminder()`
  return `void` and throw a `DaprException` unless the sidecar responds with `204`; inside `Concurrent::all()` they
  suspend the calling task. Timers invoke a method on a marked interface. The sidecar keeps them in memory: they
  survive an idle deactivation, and activate the actor again, until you delete them, the actor moves to another host or the
  sidecar stops. Reminders are persisted by Dapr and invoke `remind()`. `Reminder::$dueTime` is always a `DateInterval`: for a reminder registered by another SDK
  with a timestamp, it represents the remaining time (zero once elapsed). The runtime binds these helpers to the
  activation's type and ID before `onActivation()` runs (unless the actor overrides `init()`).
- **Reading timers and reminders:** `getTimer($name)` and `getReminder($name)` return `null` when there is none.
  `listTimers()` and `listReminders()` return all timers or reminders of the actor. Outside the actor, use
  `$client->actor->listActorTimers($reference)` and its siblings. Reminders can be read by any app that hosts the actor type,
  timers only through the sidecar that owns the actor at the moment.
  A due time registered as an interval comes back unchanged, one registered as a timestamp as the time that remains. Dapr
  does not report the number of repetitions, so `Reminder::$repetitions` is `-1` even for a limited reminder.
- **Deleting many reminders:** `$client->actor->deleteActorReminders('Counter')` deletes the reminders of every actor of a
  type, and `deleteActorReminders('Counter', $id)` those of one actor. Only an app that hosts the type may do this.
  Deleting a whole type uses the sidecar's gRPC port. The reminders of one actor are deleted one by one, so after an
  exception some may be left; call the method again.
- **Actor configuration:** Pass `ActorConfig` to configure the constructor parameters `idleTimeout`, `scanInterval`,
  `drainTimeout`, `drainEnabled`, `remindersStoragePartitions`, `keepActive`, `cacheClass` (`MemoryCache` by default, or, without reentrancy, `FileCache`
  with a private `sys_temp_dir`/`TMPDIR`), and `reentrantConfig` (`ReentrantConfig`). The Symfony `actors_config` and
  Laravel `dapr.actors_config` keys are snake_case: `idle_timeout`, `scan_interval`, `drain_timeout`, `drain_enabled`,
  `reminders_storage_partitions`, `keep_active`, `cache_class`, and `reentrancy` (`enabled`, `max_stack_depth`).

## Hosting actors without a web server

An `ActorWorker` is a long-running process that receives the calls, timers and reminders of its actors over one stream to
the sidecar. It takes the same app handler, so actors, their state and their configuration work as they do over HTTP:

```php
use Dapr\Actors\ActorWorker;
use Dapr\AppCallback\DaprAppBuilder;

$handler = new DaprAppBuilder()->actors(['Counter' => Counter::class])->build();
ActorWorker::inProcess($handler)->run(); // until SIGTERM or SIGINT, or stop()
```

In Symfony and Laravel, host the actors of your configuration with a command:

```bash
php bin/console dapr:actors               # Symfony
php artisan dapr:actors --concurrency=100 # Laravel
```

It connects to the sidecar's gRPC port (`DAPR_GRPC_ENDPOINT`, or `DAPR_GRPC_PORT` on localhost). The stream needs no PHP
extension, but turns can only overlap in one process if their SDK calls do not block, which needs `ext-curl` and the client
that the SDK builds (see [what still blocks](concurrency.md#what-still-blocks)). Without that, an actor cannot call another
actor of the same in-process worker: the call waits for a process that is waiting itself.

- **No app port:** start the sidecar of a worker without `--app-port`. Dapr refuses the stream on a sidecar that calls the
  app over HTTP, with `actor callback streaming requires a gRPC app channel`.
- **Parallelism:** `concurrency` limits the turns that run at the same time, 64 by default. An actor that calls another
  actor of the same worker occupies one turn while the other needs its own, so a limit below the number of simultaneous
  nested calls blocks them until they time out.
- **Blocking code:** in-process, another turn proceeds only while an actor waits for an SDK call. For actors that block or
  compute, use `ActorWorker::dispatchingTo('http://127.0.0.1:8080')` or `--dispatch=URL`: the worker then passes each call
  to the app's web server. The sidecar still needs no app port. A dispatched turn may take 60 seconds (`timeout: 60.0`).
  After that, the caller gets an error and Dapr admits the next call, although the web server may still be finishing the turn.
- **Stopping:** the worker answers the turns in progress before it exits, and for up to ten seconds also the calls that they
  may be waiting for. While no worker is connected, calls to its actors
  wait or fail, so run at least two instances, each with its own sidecar, if callers cannot tolerate a restart.
- **Shared sidecar:** once an actor worker has disconnected, Dapr 1.19 holds back every actor and workflow request to its
  sidecar until an actor worker connects again. A restart only delays them. If you remove the actor worker for good, restart
  the sidecar too.
- **Status:** actor streams are an alpha API of Dapr.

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

- **Lifetime:** By default, an actor activates for a turn and is evicted when the outermost turn ends, allowing any
  number of PHP processes to serve it while each reads the latest committed state. `onActivation()` therefore runs
  before every outermost turn; keep it idempotent. `onDeactivation()` runs when the sidecar deactivates the actor.
- **Cross-process reentrancy:** Nested turns share state only within a single PHP process. If a reentrant call executes
  in another process, it commits first and the outer turn will not see those updates: values already read remain stale,
  and any value derived from them will overwrite the reentrant call's write. Reassigning does not help because changes
  flush only when the outermost turn ends. Before making a call that may reenter the same actor, either defer state
  reads and writes until it returns, or flush changes early with `$this->state->saveState()` (an early commit persists
  even if the turn throws later).
- **Keeping actors in memory:** `ActorConfig(keepActive: true)` retains activated actors and their state until
  deactivation or a failed turn. Enable it only when a single long-running process serves the app; multiple processes
  would hold divergent copies.
- **One instance per activation:** Each live activation owns a fresh `Actor` instance. Factories must return a fresh
  instance of the registered class (returning an instance already held by another live activation fails activation with
  `404 ERR_ACTOR_NOT_FOUND`).
- **Reentrancy and busy turns:** Reentrant turns on the same activation nest and commit when the outermost turn
  finishes. A call is reentrant if it carries the reentrancy token of the running turn. Any other call that arrives during a
  turn, or while the actor is activating, committing, rolling back, clearing its cache or being evicted, is rejected before
  it runs with `ActorBusy` (`503 ERR_ACTOR_BUSY`). Usually Dapr holds such calls back itself, but not after it has given up
  on the running turn, for example because its caller disconnected.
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

Registration rejects classes the runtime can never serve when `ActorConfig` is built rather than on the first call:
an interface or nonexistent class name, a class not implementing `Dapr\Actors\Actor`, an abstract class, or a remote
interface method declaring more than one parameter (including optional parameters such as `?string $fallback = null`).

Each proxy class is generated once per interface into a plain PHP file and loaded with `require` (opcache-friendly, no
`eval`). Without a framework, files go to a private per-user directory, or a custom directory passed as the third
argument: `new ActorProxy($client->actor, $logger, __DIR__ . '/var/cache/dapr-proxies')`.

With a framework, inject `ActorProxy` as a service:

- **Symfony:** Writes proxies to `%kernel.cache_dir%/dapr/proxies` and pre-generates `dapr.actor_proxies` on
  `cache:warmup`.
- **Laravel:** Writes proxies to `storage/framework/cache/dapr-proxies` (`dapr.actor_proxy_cache_dir`) and pre-generates
  `dapr.actor_proxies` via `php artisan dapr:proxies` (also run by `php artisan optimize`).

Because PHP executes generated proxy files, the SDK refuses to load any file from a directory or path owned by a user
other than the current PHP user or root, writable by group or others, or behind a symlink. In those cases it falls back
to the private per-user directory, and warm-up commands emit a warning. On read-only deployments without any writable
directory, list the interfaces in `actor_proxies` and monitor for that warning.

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
