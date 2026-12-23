# Actors

An actor is a small object with an ID and its own state, for example one shopping cart per customer. Dapr finds it by its ID,
wherever it runs, and lets **one call at a time** into each actor. You need no locks and no ETags, even when many requests
change the same cart.

Use actors for many small things that change often. For a process with several steps, use a [workflow](workflows.md); for data
that is only read and written, use [state](building-blocks.md#state).

## A first actor

An actor has an interface for its callers, a class, and a state class:

```php
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface]
interface ICounter
{
    public function increment(int $amount): void;

    public function get(): int;
}

class CountState extends ActorState
{
    public int $count = 0; // public, with a default
}

class Counter extends AbstractActor implements ICounter
{
    public function __construct(
        string $id,
        private CountState $state,
    ) {
        parent::__construct($id);
    }

    public function increment(int $amount): void
    {
        $this->state->count += $amount; // saved when the call returns
    }

    public function get(): int
    {
        return $this->state->count;
    }
}
```

Register it under its type name:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->build();

new \Dapr\AppCallback\SapiEmitter()->emit($handler->handle(\GuzzleHttp\Psr7\ServerRequest::fromGlobals()));
```

```bash
PHP_CLI_SERVER_WORKERS=8 dapr run --app-id counter --app-port 8080 -- php -S 127.0.0.1:8080 public/index.php
```

In Symfony and Laravel, list the class under `actors` in the [configuration](hosting.md#handlers).

Call it from any app that knows the interface:

```php
use Dapr\Actors\ActorProxy;

$counter = new ActorProxy($client->actor)->get(ICounter::class, 'customer-7'); // in Symfony and Laravel, inject ActorProxy
$counter->increment(5);
echo $counter->get();
```

The proxy takes the type from the name of the interface: `ICounter` and `CounterInterface` both mean `Counter`. Pass another type
as the third argument.

Two things have to be in place:

- The state store needs the metadata `actorStateStore: "true"`. The one that `dapr init` creates has it.
- The app needs [several PHP workers](deployment.md#web-servers), also when it calls its own actors.

## The remote interface

Only methods on an interface marked with `#[ActorInterface]` can be called from outside, by a proxy as well as by a timer.
Everything else answers `404 ERR_ACTOR_NOT_FOUND`.

- A method has **at most one parameter**. Pass an object or an array for more.
- Parameters and results travel as JSON and are built again from the declared types
  ([typed values](client.md#typed-values)).
- A method without a parameter is called with `GET`, one with a parameter with `POST`. The attributes `#[Get]`, `#[Post]`,
  `#[Put]` and `#[Delete]` from `Dapr\Actors\Attributes` change this, for example to call an actor written in another
  language.
- Methods cannot be static, and method names do not distinguish upper and lower case.

A class that breaks these rules is rejected when you register it. To call an actor without an interface:

```php
$client->actor->invoke(
    httpMethod: 'POST',
    actor: new \Dapr\Actors\ActorReference(id: 'customer-7', actorType: 'Counter'),
    method: 'increment',
    parameter: 5,
);
```

## State

Each constructor parameter whose type extends `ActorState` receives that part of the actor's state. Its public properties are
the keys.

- **Saved together:** the changes of a call are written in one transaction when it returns. If the call throws, nothing is
  written.
- **Assign whole values.** A change inside an array or an object is not noticed: `$this->state->items[] = $item` is lost. Write
  `$this->state->items = [...$this->state->items, $item]`.
- **Defaults** belong on the property, not in the constructor. `unset($this->state->count)` deletes the key, and the property
  has its default again.

The state belongs to the actor. You cannot read it with `$client->state`.

## Timers and reminders

Both call the actor later or regularly:

| | Timer | Reminder |
| --- | --- | --- |
| Calls | a method of the remote interface | `remind()` |
| Kept by Dapr | in memory: lost when the sidecar stops or the actor moves to another host | in storage: survives restarts |
| Use for | frequent, unimportant work | anything that must happen |

```php
use Dapr\Actors\Reminder;
use Dapr\Actors\Timer;

class Cart extends AbstractActor implements ICart
{
    public function open(): void
    {
        $this->createReminder(new Reminder('expire', dueTime: new DateInterval('P1D')));
        $this->createTimer(new Timer('refresh', new DateInterval('PT5M'), new DateInterval('PT5M'), 'refreshPrices'));
    }

    public function remind(string $name, Reminder $data): void
    {
        // called after a day; $data->data holds what you passed as `data`
    }

    // ...
}
```

- Without a `period`, both fire once.
- If `remind()` throws, Dapr calls it again three times, a second apart, and then waits for the next period. A reminder without a
  period is then lost. To try longer, or not at all, pass a `failurePolicy`, which uses the gRPC port of the sidecar:
  `new Reminder('expire', $dueTime, failurePolicy: JobFailurePolicy::constant('30s', maxRetries: 100))`, from
  `Dapr\Client\JobFailurePolicy`. Such a reminder cannot have `data`, so keep that in the state of the actor. Pass the policy again
  when you create the reminder again, because `remind()` does not receive it.
- Creating a timer or reminder with an existing name replaces it and starts its time again.
- `getTimer()`, `listTimers()`, `deleteTimer()` and the same three for reminders read and remove them. Outside the actor they
  are on `$client->actor` and take an `ActorReference`.
- A due time that another SDK registered as a timestamp is returned as the time that remains. Dapr does not report how many
  repetitions are left, so `Reminder::$repetitions` is `-1`.
- `$client->actor->deleteReminders('Counter')` deletes the reminders of all actors of a type, and
  `deleteReminders('Counter', $id)` those of one actor. Only an app that hosts the type may do this. If it throws, some may be
  left: call it again.

## Life of an actor

An actor always exists; there is nothing to create or delete. By default its object lives for **one call**: the SDK builds it,
loads the state that the call uses, saves the changes and drops it again. This way any number of PHP processes can serve the
same actors.

- `onActivation()` therefore runs before every call. Do not create timers there, because that would restart them each time.
- `onDeactivation()` runs when Dapr has not used the actor for a while.
- In a single long-running process, such as an [actor worker](#hosting-actors-without-a-web-server) that runs only once,
  `keepActive` keeps the objects and their state in memory. With several processes they would overwrite each other's changes.

Set these and Dapr's own options with an `ActorConfig`, or under `actors_config` in the
[Symfony](hosting.md#symfony) and [Laravel](hosting.md#laravel) configuration:

```php
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ReentrantConfig;

$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actorConfig(new ActorConfig(
        ['Counter' => Counter::class],
        idleTimeout: new DateInterval('PT1H'),  // deactivate an actor that was not used for this long
        scanInterval: new DateInterval('PT30S'), // how often Dapr looks for idle actors
        drainTimeout: new DateInterval('PT1M'), // wait this long for a running call before an actor moves
        drainEnabled: true,
        remindersStoragePartitions: 3,          // only when Dapr keeps reminders in the state store, not in the scheduler
        reentrantConfig: new ReentrantConfig(maxStackDepth: 8),
        keepActive: false,
    ))
    ->build();
```

### An actor that calls itself through others

When actor A calls B, and B calls A again, A is still busy, and both wait until they time out. **Reentrancy** lets such a call
in. It is off unless you pass a `ReentrantConfig`.

The inner call sees the changes of the outer one only when both run in the same PHP process. In another process it reads what
was saved last, and the outer call then overwrites its changes. So before a call that may come back, either touch no state, or
save it early with `$this->state->saveState()`. What you save early stays, even if the call throws later.

### Busy actors

Dapr normally holds back a second call until the first one has ended. If Dapr has given up on the first call, for example
because its caller disconnected, the second one arrives while the first still runs. The SDK then rejects it before it does
anything, with `503 ERR_ACTOR_BUSY`, and it can be repeated.

An exception in an actor method gives the caller a `500 ERR_CALLBACK_FAILED`. The details are only in the log of the app that
hosts the actor.

## Hosting actors without a web server

An `ActorWorker` is a long-running process that receives the calls over a stream to the sidecar. The actors stay the same:

```php
use Dapr\Actors\ActorWorker;
use Dapr\AppCallback\DaprAppBuilder;

$handler = new DaprAppBuilder()->actors(['Counter' => Counter::class])->build();
ActorWorker::inProcess($handler)->run(); // until SIGTERM or SIGINT, or stop()
```

In Symfony and Laravel, a command hosts the actors of your configuration:

```bash
php bin/console dapr:actors               # Symfony
php artisan dapr:actors --concurrency=100 # Laravel
```

For how to run it in production, see [Workers](deployment.md#workers).

- **No app port:** start its sidecar without `--app-port`. With one, Dapr calls the app over HTTP and refuses the stream with the message
  `actor callback streaming requires a gRPC app channel`.
- **Parallelism:** up to 64 calls run at the same time (`concurrency`). An actor that calls another one of the same worker takes
  two of these places. In-process, another call proceeds only while an actor waits for the SDK.
- **Blocking code:** for actors that compute or use a blocking library, `ActorWorker::dispatchingTo('http://127.0.0.1:8080')` or
  `--dispatch=URL` passes each call to your web server. A call may then take 60 seconds (`timeout`). After that the caller gets an
  error, although the web server may still be working.
- **Stopping:** the worker finishes the running calls first. Calls that arrive while no worker is connected wait or fail, so run
  two workers, each with its own sidecar, if callers cannot tolerate a restart.
- **Removing the worker:** restart its sidecar as well. After an actor worker has disconnected, Dapr 1.19 holds back every actor
  and workflow request of the sidecar until one connects again.

Actor streams are an alpha API of Dapr.

## Dependencies

The constructors of actors and states can ask for services as well. In Symfony and Laravel they come from the container. In
plain PHP, register them:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->service(Mailer::class, $mailer) // DaprClient and the logger are always there
    ->build();
```

To use a container of your own, pass an adapter to `objectFactory()`: `Dapr\Bridge\PhpDi\PhpDiObjectFactory` for php-di, or
`Dapr\Bridge\Psr11\Psr11ObjectFactory` for any PSR-11 container. With php-di, state objects need the definition
`ActorHandler::class => fn(DaprClient $client) => $client->actor`.

## Generated proxy classes

`ActorProxy` writes a PHP class for each interface, once, into a private directory of the user, or the directory you pass as
third argument to its constructor. Symfony uses `%kernel.cache_dir%/dapr/proxies`, Laravel
`storage/framework/cache/dapr-proxies`.

On a read-only file system, create them during the build: list the interfaces under `actor_proxies` and run
`php bin/console cache:warmup` or `php artisan dapr:proxies`.

The SDK only loads files that belong to the PHP user or root, are not writable by others and are not behind a symlink.
Otherwise it uses the private directory, and the two commands print a warning.
