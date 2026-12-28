# Actors

An actor is a small object with an ID and its own state, for example one shopping cart per customer. Dapr finds it by its ID,
wherever it runs, and lets **one call at a time** into each actor. You need no locks and no ETags, even when many requests
change the same cart.

Use actors for many small things that change often. For a process with several steps, use a [workflow](workflows.md); for data
that is only read and written, use [state](building-blocks.md#state).

## A first actor

An actor has an interface for its callers, a class, and a state class:

```php
use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface]
interface ICounter
{
    public function increment(int $amount): void;

    public function get(): int;
}

class CountState
{
    public int $count = 0; // public, with a default
}

class Counter extends Actor implements ICounter
{
    public function increment(int $amount): void
    {
        $this->state(CountState::class)->count += $amount; // saved when the call returns
    }

    public function get(): int
    {
        return $this->state(CountState::class)->count;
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

In Symfony and Laravel, list the class under `actors` in the [configuration](integration.md#handlers).

Call it from any app that knows the interface:

```php
use Dapr\Actors\ActorProxy;

$counter = new ActorProxy($client->actor)->get(ICounter::class, 'customer-7'); // in Symfony and Laravel, inject ActorProxy
$counter->increment(5);
echo $counter->get();
```

The proxy takes the type from the name of the interface: `ICounter` and `CounterInterface` both mean `Counter`. Pass another type
as the third argument.

All apps in the same Dapr namespace share the type names. If two different apps register the type `Counter`, Dapr spreads its actors over
both, and their state seems to come and go. So give each app names of its own.

Two things have to be in place:

- The state store needs the metadata `actorStateStore: "true"`. The one that `dapr init` creates has it.
- The app needs [several PHP workers](integration.md#several-php-workers), also when it calls its own actors.

## The remote interface

Only methods on an interface marked with `#[ActorInterface]` can be called from outside, by a proxy as well as by a timer.
Everything else answers `404 ERR_ACTOR_NOT_FOUND`.

- A method has **at most one parameter**. Pass an object or an array for more.
- Parameters and results travel as JSON and are built again from the declared types
  ([typed values](client.md#typed-values)).
- Methods cannot be static, and method names do not distinguish upper and lower case.

A class that breaks these rules is rejected when you register it. To call an actor without an interface:

```php
$client->actor->invoke(new \Dapr\Actors\ActorReference(id: 'customer-7', actorType: 'Counter'), 'increment', 5);
```

## State

The state is an object of an ordinary class. Its public properties are the keys. `$this->state(CartState::class)` loads it, and
returns the same object for the rest of the call:

```php
class CartState
{
    /** @var list<string> */
    public array $items = [];
    public ?DateTimeImmutable $orderedAt = null;
    public string $total = '0.00'; // a decimal as a string, see below
}

class Cart extends Actor implements ICart
{
    public function add(string $item): void
    {
        $cart = $this->state(CartState::class);
        $cart->items[] = $item;
        $cart->orderedAt = null;
    }

    // ...
}
```

- **Saved together:** when the call returns, all changes are written in one transaction, also those inside arrays and objects.
  If the call throws, nothing is written. A property that has the same value as before is not written.
- **Every change counts.** `$cart->due->modify('+30 days')` changes the stored date, even if you only wanted to compute one. Use
  `DateTimeImmutable`, or `clone` first.
- **Defaults** belong on the property, not in the constructor. Give every property one, because reading a property without a value
  throws. Defaults are not stored.
- **Deleting:** `unset($cart->total)` deletes the key. Reading the property in the same call then throws; from the next save on, it
  has its default again.
- **Properties:** they are public, not `readonly`, and have no hooks. Properties that only compute a value from others are fine.
  Private ones are not saved, and neither is a property that the class does not declare, for example because of a typing error.
- **Types** must fit the stored data. If one value does not, every call that loads the class fails with an error that names the property.
- **Decimals:** store amounts as strings, such as `'19.90'`. Dapr shortens long fractions: `0.1234567890123` comes back as
  `0.123457`.

The state belongs to the actor. You cannot read it with `$client->state`.

### Large state

A class is loaded as a whole, with one read per property. If most calls need only a part, split the state into several classes:

```php
$cart = $this->state(CartState::class);       // small, needed by every call
$history = $this->state(HistoryState::class); // loaded only by the calls that ask for it
```

The changes of all classes are still saved together. The keys are only the names of the properties, so you can move a property to another
class without touching the stored data. Two classes of an actor cannot declare the same property.

### Saving early and undoing changes

`$this->saveState()` saves the changes now. They stay, even if the call throws later. `$this->rollBack()` gives the objects the values
that were saved last. The same happens when a [nested call](#an-actor-that-calls-itself-through-others) of the actor fails.

After that, take nested objects from the state again: `$address = $cart->address` from before is no longer a part of it.

With [concurrent tasks](concurrency.md), a task can write while the call is already being saved at its end. This write comes too late:
it is undone, and the log has an error that names the property. The call still succeeds. (If an inner call of the actor still runs,
the write is saved with that one, or lost without a log entry if that one fails.) So wait for all tasks before the
method returns, as `Concurrent::all()` does.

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

class Cart extends Actor implements ICart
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
loads the state that the call asks for, saves the changes and drops it again. This way any number of PHP processes can serve the
same actors.

- `onActivation()` therefore runs before every call. Do not create timers there, because that would restart them each time.
- `onDeactivation()` runs when Dapr has not used the actor for a while.
- In a single long-running process, such as an [actor worker](#hosting-actors-without-a-web-server) that runs only once,
  `keepActive` keeps the objects and their state in memory. With several processes they would overwrite each other's changes.

Set these and Dapr's own options with an `ActorConfig`, or under `actors_config` in the
[Symfony](integration.md#symfony) and [Laravel](integration.md#laravel) configuration:

```php
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ReentrantConfig;

$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actors(new ActorConfig(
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
was saved last, so save your changes with `$this->saveState()` before a call that may come back. The outer call does not see
what the inner one has changed there. It keeps the values that it has loaded, and overwrites only the properties that it
changes itself. So load a state that both change only after the call that may come back.

In the same process, the changes of both are saved when the outer call ends. If it ends while the inner one still runs, for
example because it stopped waiting for B, this also saves what the inner call has changed so far. That part stays, even if the
inner call fails later. If the outer call fails while the inner one still runs, the inner one fails too, and what
neither has saved yet is lost.

If the inner call fails while the outer one still runs, all unsaved changes are undone: those of both, and those of earlier inner
calls that succeeded. The outer call can catch the failure and go on, and what it writes after that is saved. But it only
succeeds if every actor call that it was waiting for when the inner one began then fails with an answer from Dapr. Otherwise its
caller gets `500 ERR_CALLBACK_FAILED`, and its unsaved changes are lost. This happens when

- the outer call stopped waiting, for example after a timeout,
- B caught the failure and answered as if nothing had happened, or
- the outer call made several actor calls at the same time, and one of them succeeded or ended earlier. The SDK cannot see which one
  led back, so it reports an error even if the outer call caught the right failure.

Other inner calls that still run at that moment fail as well.

So make actor calls that may come back one after the other if you want to handle their failures, and let B pass on a failure that it
does not handle. The SDK cannot notice if B hides the failure and then fails for another reason, or if B answers first and calls back
later while the outer call waits for another actor that fails. The outer call can then succeed although its changes were undone. What the outer call saved with
`$this->saveState()` before stays saved, even if it then reports an error.

### Busy actors

Dapr normally holds back a second call until the first one has ended. If Dapr has given up on the first call, for example
because its caller disconnected, the second one arrives while the first still runs. The SDK then rejects it before it does
anything, also if the first one runs in another PHP process. Its caller gets a `DaprException` whose message contains
`ERR_ACTOR_BUSY`, and can repeat the call. The same happens to any call that arrives while the changes of another one are being saved.
Dapr repeats a rejected reminder like one that has failed: three times, a second apart. If your calls may run longer without a caller,
give a reminder without a period a [`failurePolicy`](#timers-and-reminders), or it can be lost.

- The PHP processes that serve an actor recognize each other by files in PHP's folder for temporary files, for example
  `/tmp/dapr-actor-locks-1000`. So they need the same folder and the same user, and must be able to write there. Otherwise actor calls
  fail with a message that names the folder. To use another one, set the environment variable `TMPDIR`, or `sys_temp_dir` in `php.ini`.
  Do not empty the folder while the app runs: calls that run at that moment could then overlap with the next ones.
- A process that dies frees its actors. If it had forked a child process during the call, the actor stays busy until the child has ended too.
- If Dapr deactivates an actor whose call still runs in another process, `onDeactivation()` is not called.
- When Dapr moves an actor to another machine, it waits for a running call only as long as `drainTimeout`. After that, calls could overlap.
- With reentrancy, a call that Dapr repeats by a [resiliency policy](https://docs.dapr.io/operations/resiliency/) after a timeout looks like
  one that comes back, and is let in. Set no timeout with retries for such actors.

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

For how to run it in production, see [Workers](workers.md).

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

The constructors of actors can ask for services as well. State classes cannot, because they only hold data. In Symfony and Laravel they come from the container. In
plain PHP, register them:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->service(Mailer::class, $mailer) // DaprClient and the logger are always there
    ->build();
```

To use a container of your own, pass an adapter to `objectFactory()`: `Dapr\Bridge\PhpDi\PhpDiObjectFactory` for php-di, or
`Dapr\Bridge\Psr11\Psr11ObjectFactory` for any PSR-11 container.

## Generated proxy classes

`ActorProxy` writes a PHP class for each interface, once, into a private directory of the user, or the directory you pass as
third argument to its constructor. Symfony uses `%kernel.cache_dir%/dapr/proxies`, Laravel
`storage/framework/cache/dapr-proxies`.

On a read-only file system, create them during the build: list the interfaces under `actor_proxies` and run
`php bin/console cache:warmup` or `php artisan dapr:proxies`.

The SDK only loads files that belong to the PHP user or root, are not writable by others and are not behind a symlink.
Otherwise it uses the private directory, and the two commands print a warning.
