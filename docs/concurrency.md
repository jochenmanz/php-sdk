# Concurrency

Inside [`Concurrent::all()`](#concurrentall) or [`Concurrent::race()`](#concurrentrace), the client's synchronous-looking
methods suspend their task at each pollable I/O wait instead of blocking, allowing multiple calls to run concurrently on
a single thread. An operation can wait more than once: `state->delete()` sends one request per key in parallel, and the
workflow and sidecar wait methods poll with `Concurrent::delay()`. This guide covers what suspends, what still blocks,
and how to drive the scheduler from a host event loop.

```php
use Dapr\Concurrency\Concurrent;

[$user, $cart] = Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
); // about one call's latency, not two
```

Most code never needs to think about the scheduler: outside a group, the same methods block normally. Operations the
scheduler cannot poll block the entire group until they complete, and streams passed to or from your code behave the
same way. A foreign await is not a safe fallback: it suspends the task's fiber without notifying the scheduler, leaving
it permanently stranded (see [Limits](#limits)).

## `Concurrent::all()`

`Concurrent::all(\Closure ...$tasks)` registers and starts all closures, returning their results under the original
argument keys (positional order or named keys) regardless of completion order. An empty call returns `[]`. A closure
that throws before suspending can cancel siblings that have not started yet.

```php
['user' => $user, 'cart' => $cart] = Concurrent::all(
    user: fn() => $client->state->get('statestore', 'user'),
    cart: fn() => $client->state->get('statestore', 'cart'),
);
// ['user' => ..., 'cart' => ...]
```

- Groups nest. A closure may call `all()` itself and every level runs together, so a group inside a group costs no
  extra latency.
- A group runs until every closure that started has ended. A closure may return any value; exceptions are handled by
  [cancellation](#cancellation).
- State that a client method is built on suspends too: `StateManager`, `TransactionalState`, `DaprCachePool`,
  `DaprLockStore`, actors called through a proxy, and workflows and pub/sub over HTTP.
- The result of a closure is the value its blocking twin returns, so `$client->state->get(...)` gives a `StateItem` and
  `->key` reads the key.

## `Concurrent::race()`

`Concurrent::race(\Closure ...$tasks)` runs the closures concurrently and returns the result of the first one
that succeeds. The other tasks, and the tasks of any `all()` or `race()` inside them, are cancelled the same way as in
[Cancellation](#cancellation); their cleanup finishes before the winner is returned.

```php
$fastest = Concurrent::race(
    fn() => $client->state->get('statestore', 'replica-a'),
    fn() => $client->state->get('statestore', 'replica-b'),
); // the first replica to answer; the other call is cancelled
```

- A failure before any success cancels the remaining tasks and is rethrown once they have ended, like the first failure
  of `all()`. A success that arrives first wins even when a slower sibling would have failed.
- Each closure's result is returned as-is. Use `all()` when you need every result under its argument key.
- `race()` nests with `all()` in either direction: a race inside a group cancels only its own losers.
- A loser's exception or return value after the win is discarded, and a loser that has not started yet never runs.
- `race()` needs at least one closure and throws `\InvalidArgumentException` for an empty call; use `all()` to get `[]`
  for no work.

## Pausing a task: `Concurrent::delay()`

`Concurrent::delay($seconds)` pauses only the calling task; sibling tasks continue running. Outside a group it sleeps,
so the same code works synchronously.

```php
$result = Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    function () use ($client): mixed {
        Concurrent::delay(0.5); // back off before this call; the state read above is not held up
        return $client->invoke->invoke('billing', 'total', ['id' => 'order-1']);
    },
);
```

The duration must be finite, non-negative, and representable by `usleep()`; otherwise `\InvalidArgumentException` is
thrown.

Inside a task, wait only through the SDK: a host library's await (`Amp\delay()`, `React\Async\await()`, a Swoole
channel) suspends the task's fiber without notifying the scheduler, which will never resume it. Use
`Concurrent::delay()` instead.

## Cancellation

The first failure cancels every sibling and descendant of its group: their pending calls are aborted and
`Dapr\Exceptions\TaskCancelled` is thrown into them at the call they are suspended on, so their `finally` blocks run.
Once all of them have ended, the first failure is rethrown and the later ones are discarded.

A `race()` cancels its losers the same way as soon as one task succeeds: their pending calls and delays are dropped,
their `finally` blocks run, and the winner is returned once they have all ended.

```php
use Dapr\Concurrency\Concurrent;

try {
    Concurrent::all(
        function (): void {
            Concurrent::delay(0.05); // give the sibling time to start
            throw new \RuntimeException('billing is down');
        },
        function () use ($client): mixed {
            try {
                Concurrent::delay(5.0); // it is here that the failure throws TaskCancelled
                return $client->state->get('statestore', 'slow');
            } finally {
                // runs before the group reports the failure
            }
        },
    );
} catch (\RuntimeException $e) {
    // the failure that cancelled the sibling
}
```

- `TaskCancelled` implements `Dapr\Exceptions\DaprThrowable` but is **not** a `DaprException`, so `catch (DaprException)`
  does not swallow it.
- Code that catches it may still make cleanup calls, including sidecar calls; the group waits for them. A task that
  waits on a nested group is cancelled only after that group has ended, so cleanup in the descendants finishes first.
- A call that never completes keeps its group waiting until the HTTP client's timeout expires. There is no timeout for
  a group as a whole.

## What still blocks

These calls hold up the whole group (or host loop) while they run, because they are not one pollable request:

| Call | Why |
| --- | --- |
| `binaryStore->getStream()`, `crypto->encryptStream()`, `crypto->decryptStream()` | Streamed responses block until response headers arrive; Guzzle's stream handler runs the request outside the polled cURL handle, and you drain the stream afterward. These calls cannot be cancelled while in flight. |
| `invoke->invoke()`, `invoke->invokeMethod()`, `binaryStore->set()` with a PSR-7 stream body | cURL reads the caller's stream while the scheduler polls, outside the calling task, so the call blocks until the request body is sent. |
| `configuration->subscribe()` (deprecated) | Reads a stream with blocking I/O until it closes or the callback stops it. Run it in a dedicated worker process; prefer `configuration->register()`. |
| A non-polled client | Clients from `DaprHttpClient::create()` or a custom `GuzzleHttp\Client` are not polled, so their calls block. Polled clients from `DaprHttpClient::fromEnvironment()` or `DaprHttpClient::sidecar()` stay polled when passed to `DaprClient::create(httpClient: ...)`. Without `ext-curl`, there is no multi handle and all calls block. |
| Actor state property reads | `ActorState::__get()` blocks because PHP holds a property hook's recursion guard while its fiber is suspended. |

`configuration->subscribe()` and the streamed calls are also described in [the client guide](client.md#asynchronous-calls).

## Context

The SDK keeps per-fiber state, currently the actor reentrancy token. Tasks started by `Concurrent::all()` or
`Concurrent::race()` inherit the state of the fiber that called it, so an actor's token follows its calls into the
tasks.

A fiber the SDK did not create does not inherit it: `Amp\async()`, `React\Async\async()`, a Swoole coroutine or a raw
`new \Fiber`. Capture the state where the work starts and run the work inside the captured context. A raw `\Fiber` is
enough here because the client call then waits blockingly and needs no other fiber to resume it:

```php
use Dapr\Actors\ActorReference;
use Dapr\Concurrency\Concurrent;

$context = Concurrent::capture();
$actor = new ActorReference('work-1', 'MyActor');

$fiber = new \Fiber(static function () use ($context, $actor, $client): void {
    $context->run(static function () use ($actor, $client): void {
        // the actor reentrancy token of the fiber that captured $context is visible here
        $client->actor->invokeActorMethod('POST', $actor, 'work');
    });
});

$fiber->start();
```

`Context::run()` puts the current fiber's state back afterwards, so the surrounding fiber is unchanged. `TaskCancelled`
crosses the context like any other exception.

## Driving a host event loop

A top-level `all()` or `race()` drives the scheduler itself: it pumps until its group has ended. Called from inside a
host event loop (Revolt, ReactPHP, Swoole), that busy loop blocks the host. The scheduler exposes two seams so the host
can drive it instead:

- `Scheduler::get()->pump()` executes one scheduling round: it polls the clients' cURL handles, drains Guzzle's promise
  callbacks, and advances every runnable task. It is cheap and meant to be called from a short periodic host timer.
- `Scheduler::get()->setWaiter($waiter)` controls how a top-level `all()` or `race()` waits for its group. The waiter
  receives `$whenSettled`: calling `$whenSettled($wake)` arranges for `$wake` to run from `pump()` after the group has
  ended and Guzzle's promise queue has drained (or immediately when the group has already ended). `$wake` must schedule the host
  resumption through the host's own loop rather than resuming synchronously inside `pump()`. Pass `null` to restore the
  default blocking loop. Return from the waiter without suspending when it cannot resume the call on its host loop — no
  current PHP Fiber for Amp and React, not in a Swoole coroutine — so the scheduler falls back to its own pump loop.

```php
use Dapr\Concurrency\Scheduler;

$scheduler = Scheduler::get();

$scheduler->setWaiter(static function (\Closure $whenSettled): void {
    if (\Fiber::getCurrent() === null) {
        return; // not on the host loop: let all() pump the scheduler
    }

    // Hand $whenSettled a callback that resumes this fiber through the host loop (a Revolt suspension,
    // a React deferred, a Swoole channel), then suspend the fiber: the host loop keeps running.
});

// The host's periodic timer, every few milliseconds while anything is pending:
$scheduler->pump();
// and once $scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0, stop that timer.
```

Two counters help a host timer decide when to stop: `liveTasks()` reports unfinished tasks, and `inFlight()` reports
unsettled transfers and delays. Both return `0` when the SDK is idle.

For the client, use a transport whose cURL handle does not block the host loop while it is polled:

```php
$client = \Dapr\Client\DaprClient::create(
    httpClient: \Dapr\Client\DaprHttpClient::fromEnvironment(selectTimeout: 0.0),
);
```

`selectTimeout: 0.0` makes the scheduler's `curl_multi_select` return immediately. The default, 0.02 s, also works,
but a host loop waits up to that long on every pump. This bounds only the select wait: a blocking call or a streamed
call inside a task still stalls the loop. `DaprHttpClient::sidecar()` always uses the default, so build the client
through `fromEnvironment()` for a host loop.

The three ready-made adapters below install the waiter and the timer for you.

## Host adapters

Each adapter is a thin wrapper around `Scheduler::get()->pump()` and `Scheduler::get()->setWaiter()`: it suspends a
top-level `all()` or `race()` on its own loop and pumps the scheduler from a short timer until `liveTasks()` and
`inFlight()` are both 0, then stops the timer again. They change nothing in the scheduler itself.

| Adapter | Needs | Suspends a group on | Pumps from |
| --- | --- | --- | --- |
| `Dapr\Bridge\Amp\HostLoop` | `amphp/amp` | a Revolt suspension (`Revolt\EventLoop::getSuspension()`) | `Revolt\EventLoop::repeat()`, 5 ms by default |
| `Dapr\Bridge\React\HostLoop` | `react/event-loop`, `react/async` | `React\Async\await()` on a `React\Promise\Deferred` | `React\EventLoop\Loop::addPeriodicTimer()`, 5 ms by default |
| `Dapr\Bridge\Swoole\HostLoop` | `ext-swoole` | a `Swoole\Coroutine\Channel` | `Swoole\Timer::tick()`, 5 ms by default |

Each host library is optional; it is listed under `suggest` in `composer.json` and installed only by the apps that use
it.

Create one adapter per process and install it around the whole workload: `install()` before the first host-driven
`Concurrent::all()` or `Concurrent::race()`, `stop()` after the last call has returned. The timer and the waiter are
shared: a second `install()` replaces the waiter, and `stop()` cancels the timer, so stopping from one call's cleanup
leaves another call that is still waiting without a timer to resume it.

### Amp

```php
use Dapr\Bridge\Amp\HostLoop;
use Dapr\Concurrency\Concurrent;

$loop = new HostLoop(); // one per process, period: 0.005 seconds by default
$loop->install();

try {
    $result = \Amp\async(static fn(): array => Concurrent::all(
        fn() => $client->state->get('statestore', 'user'),
        fn() => $client->state->get('statestore', 'cart'),
    ))->await();
} finally {
    $loop->stop();
}
```

### ReactPHP

```php
use Dapr\Bridge\React\HostLoop;
use Dapr\Concurrency\Concurrent;

$loop = new HostLoop();
$loop->install();

try {
    $result = \React\Async\await(\React\Async\async(static fn(): array => Concurrent::all(
        fn() => $client->state->get('statestore', 'user'),
        fn() => $client->state->get('statestore', 'cart'),
    )()));
} finally {
    $loop->stop();
}
```

### Swoole

```php
use Dapr\Bridge\Swoole\HostLoop;
use Dapr\Concurrency\Concurrent;

// Swoole's cURL hooks break Guzzle 8 and must stay off
\Swoole\Coroutine::set([
    'hook_flags' => \SWOOLE_HOOK_ALL & ~(\SWOOLE_HOOK_CURL | (defined('SWOOLE_HOOK_NATIVE_CURL') ? \SWOOLE_HOOK_NATIVE_CURL : 0)),
]);

$loop = new HostLoop();
$loop->install();

try {
    $result = null;
    \Swoole\Coroutine\run(static function () use ($client, &$result): void {
        $result = Concurrent::all(
            fn() => $client->state->get('statestore', 'user'),
            fn() => $client->state->get('statestore', 'cart'),
        );
    });
} finally {
    $loop->stop();
}
```

### Using an adapter

- Call `install()` once, around the whole workload rather than inside each call. The waiter suspends a top-level `all()`
  on the host loop only when the call has a current PHP Fiber (Amp and React) or runs in a Swoole coroutine. Without
  one, the waiter returns and `all()` falls back to its own pump loop instead of hanging. A raw `new \Fiber` does have
  a current Fiber, so Amp and React suspend it on the host loop; only use a raw Fiber with the adapter when that loop
  is being driven.
- Call `stop()` after the last host-driven call has returned: it reinstalls the default blocking waiter and cancels the
  timer. Leaving the waiter installed is fine; leaving a timer behind keeps a host loop alive, and stopping while
  another group is still waiting strands that group.
- `running()` reports whether the periodic timer is still active, and `ticks` counts its pumps (useful in tests).
- Build the client as in [Driving a host event loop](#driving-a-host-event-loop), with `selectTimeout: 0.0`, so the
  scheduler's select wait never blocks the loop. A blocking or streamed call still stalls it. The examples are in
  `examples/amp`, `examples/react` and `examples/swoole`.

## Limits

- Only one scheduler exists per process, and it uses Guzzle's process-wide promise queue.
- The scheduler cannot interrupt a wait issued by an external fiber runtime: a host library's await inside a task
  suspends the fiber without notifying the scheduler, leaving it stranded and un-cancellable. Use only SDK calls and
  nested `all()`/`race()` inside a task.
- A blocking call inside a host loop stalls that loop for its duration.
- Swoole's curl hooks (`SWOOLE_HOOK_CURL` and `SWOOLE_HOOK_NATIVE_CURL`) break Guzzle 8 and must stay off.
