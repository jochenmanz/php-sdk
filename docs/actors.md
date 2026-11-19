# Actors

An actor has an interface that callers use (put it in a package both sides share), a class that extends
`AbstractActor` and implements it, and a type name you register it under.

```php
<?php
/**
 * Actor that keeps a count
 */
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
that handler and only sets the type and ID, also when it was built without an `ActorHandler` of its own. If the
factory hands one instance to several activations, the helpers address the activation whose turn is running, and
after a reentrant turn on another activation they address the enclosing one again. An actor that declares its own
`init()`, even one that keeps the trait's method under another name, sets up its helpers itself or through its
factory: the runtime calls neither method.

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

An `ActorRuntime` retains each activated actor and its state until deactivation
or a failed turn. Keep the runtime alive across requests in a long-lived worker
to preserve activation-local fields. A fresh runtime (including ordinary
per-request PHP) creates a fresh local activation; hooks must therefore be
idempotent across process restarts and must not promise a once-only external
side effect over the distributed actor's lifetime.

`ActorRuntime::deactivateActor($actor)` deactivates an instance the runtime holds under the type and ID the sidecar
activated it with, whatever `getType()` and `getId()` answer. For an instance the runtime does not hold, it runs
`onDeactivation()` and clears the cache of the given type, or else the declared type, and the instance's ID, unless
another instance is active under that type and ID once `onDeactivation()` returned. That activation and its cache are
kept. The deactivate callback also goes through `deactivateActor()`, so a host can override it in an `ActorRuntime`
subclass; the base method then deactivates the type and ID the sidecar addressed, such as `007` for an actor whose
`getId()` answers 7. Called from a turn on the instance, including a turn the override starts, it deactivates the
activation of that turn. Called from `onActivation()`, it addresses the type and ID being activated, which refuses it
(see below), so the activation fails. When a factory hands one instance to several activations, outside a turn on it,
pass the type of one of them: without one, or with a type that none of them has, such as the declared type,
`deactivateActor()` throws `Dapr\Exceptions\IllegalStateTransition` before `onDeactivation()` runs, instead of
guessing, and a retiring activation still counts until its cache is cleared. When an activation takes the instance
while `deactivateActor()` asks it for its ID and type, that activation is deactivated, or refuses the call, as if it
had held the instance from the start. When
a turn begins on the activation while its `onDeactivation()` waits on a Fiber, the activation is dropped and its cache
cleared once that turn committed. When several deactivations of one type and ID overlap, the cache is cleared once:
a deactivation whose `onDeactivation()` returns after another cleared the cache leaves it alone. One that returns
while the type and ID are being activated leaves the cache to that activation: kept if it succeeds, cleared if it
fails.

Turns that begin while another turn on the same activation runs, such as reentrant calls, nest in it, and the
outermost turn commits. Once the outermost turn returned or threw, it commits or rolls back and keeps or drops the
activation. A turn on that activation that begins meanwhile, in another Fiber while the commit waits on the sidecar,
is refused before it runs. The same applies while the actor is being activated, for example while a timer that
`onActivation()` creates waits on the sidecar, and while its cache is being cleared. `resolveActor()` and direct
`deactivateActor()` calls throw `Dapr\Exceptions\Http\ActorBusy`, also for an instance whose cache is still being
cleared, and the actor callback answers `503` with `ERR_ACTOR_BUSY`. The refused call changed nothing, so retry it.
Once the turn ended, the retry runs on the same activation, or on a fresh one when that turn deactivated the actor or
failed. Other actors and other IDs are not affected. The runtime does not queue the call: a synchronous PHP call cannot
wait for a Fiber that its host runs.

Only that refusal answers `503`. An `ActorBusy` that an actor's own call to another actor throws, and that the actor
does not handle, fails the turn like any other exception, because the turn may have changed something already: the
callback answers `500`. The runtime can only vouch for its own admission: it answers `503` when the base
`resolveActor()` refused the callback's own reference and call before the call ran. An `ActorRuntime` subclass whose
`resolveActor()` override works before it passes the call on, or while it propagates the refusal, owns the retry
safety of that work: an `ActorBusy` the override raises itself, such as from a call to another actor, answers `500`,
and so does every refusal when the override passes the base its own wrapper of the call. Thrown from
`onActivation()`, it fails the activation, which answers `404`. A failed activation answers `404` with its own error
as the cause even when the logger throws while recording it, and the cache it was left to clear is cleared whatever
the logger does. When the cache cannot be cleared after a deactivating turn committed, the call fails, but the commit
stands.

## Calling an Actor

Describe the actor's methods in an interface, and ask `ActorProxy` for a client of it. The proxy implements that
interface, so it can be passed to anything that type-hints `ICounter`; each call goes through the sidecar to the actor
with that ID:

```php
<?php
use Dapr\Actors\ActorProxy;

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
files go to the system temp directory; pass a directory of your own as the third argument:
`new ActorProxy($client->actor, $logger, __DIR__ . '/var/cache/dapr-proxies')`.

With a framework, inject `ActorProxy` like any service. The Symfony bundle keeps the files in
`%kernel.cache_dir%/dapr/proxies` and generates the interfaces you list under `dapr.actor_proxies` during
`cache:warmup`. The Laravel provider uses `storage/framework/cache/dapr-proxies` (`dapr.actor_proxy_cache_dir`) and
generates `dapr.actor_proxies` with `php artisan dapr:proxies`, which `php artisan optimize` runs. Proxies that were
not generated ahead of time are written on first use, so a read-only deployment should list its interfaces.

You can also call an actor without an interface:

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
