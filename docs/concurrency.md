# Concurrency

Run several calls to the sidecar at the same time, on one thread and without promises or callbacks. Two reads of 50 ms then
take 50 ms together:

```php
use Dapr\Concurrency\Concurrent;

[$user, $cart] = Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
);
```

This works because each closure runs in a PHP Fiber. A client method that waits for the sidecar suspends its fiber, and the
others continue. Outside of `Concurrent`, the same methods simply wait. You need `ext-curl`; without it the calls run one after
the other.

Only calls through this SDK suspend. A database query or `sleep()` stops all closures, see
[What still blocks](#what-still-blocks).

## `Concurrent::all()`

`all()` returns the results in the order of the arguments, or under their names:

```php
['user' => $user, 'cart' => $cart] = Concurrent::all(
    user: fn() => $client->state->get('statestore', 'user'),
    cart: fn() => $client->state->get('statestore', 'cart'),
);
```

- To run a list of closures, unpack it: `Concurrent::all(...$closures)`. All of them start at once.
- A closure may contain any code and several calls, also another `all()`.
- Everything built on the client works inside: `StateManager`, actor proxies, workflows, publishing, the cache pool and the lock
  store.
- If a closure throws, the others are [cancelled](#cancellation), and `all()` throws that exception.

## `Concurrent::race()`

`race()` returns the result of the closure that finishes first, and cancels the others:

```php
$fastest = Concurrent::race(
    fn() => $client->state->get('replica-a', 'user'),
    fn() => $client->state->get('replica-b', 'user'),
);
```

A failure counts as well: if the first closure to finish throws, `race()` throws. It needs at least one closure.

## `Concurrent::delay()`

`Concurrent::delay(0.5)` pauses only the closure that calls it, for half a second. Outside of a group it sleeps. Use it instead
of `sleep()` and `usleep()`.

```php
$result = Concurrent::race(
    fn() => $client->invoke->invoke('billing', 'total', ['id' => 'order-1']),
    function (): never {
        Concurrent::delay(2.0);
        throw new \RuntimeException('billing took too long');
    },
); // a timeout for any piece of work
```

## Cancellation

When one closure fails, or wins a race, the pending calls of the others are aborted. At the place where a closure waits,
`Dapr\Exceptions\TaskCancelled` is thrown, so its `finally` blocks run:

```php
Concurrent::all(
    fn() => $client->invoke->invoke('billing', 'total', ['id' => 'order-1']), // suppose this fails
    function () use ($client): mixed {
        try {
            return $client->state->get('statestore', 'report');
        } finally {
            // clean up here; calls to the sidecar still work
        }
    },
);
```

- Catch `DaprException` inside a closure, not `\Throwable`: otherwise you catch `TaskCancelled` too and the work goes on.
- `all()` and `race()` return or throw after every closure has ended, and later failures are discarded.
- A write that is cancelled may still have reached the sidecar.

## What still blocks

These calls stop all closures of the group, and an event loop, until they are done:

| Call | Why |
| --- | --- |
| Your own I/O: a database, `file_get_contents()`, `sleep()` | PHP waits for it without the SDK. |
| `binaryStore->getStream()`, `crypto->encryptStream()`, `crypto->decryptStream()` | The answer is a stream that you read yourself. These calls cannot be cancelled. |
| `invoke` and `binaryStore->set()` with a stream as body | Your stream is read while the request is sent. |
| A client with a Guzzle client of your own, or one from `DaprHttpClient::create()` | The SDK cannot watch its connections. Clients from `DaprHttpClient::fromEnvironment()` and `sidecar()` do not block. |
| Reading a property of an actor's state for the first time | PHP cannot suspend inside a property hook. |

## With Amp, ReactPHP or Swoole

`Concurrent::all()` waits in a loop of its own. In an app with an event loop this would stop everything else, so install the
adapter for your loop:

| Loop | Adapter | Needs |
| --- | --- | --- |
| Amp (Revolt) | `Dapr\Bridge\Amp\HostLoop` | `amphp/amp` |
| ReactPHP | `Dapr\Bridge\React\HostLoop` | `react/event-loop`, `react/async` |
| Swoole | `Dapr\Bridge\Swoole\HostLoop` | `ext-swoole` |

Create the client with `selectTimeout: 0.0`, so that it never waits while the loop has other work:

```php
$client = \Dapr\Client\DaprClient::create(
    httpClient: \Dapr\Client\DaprHttpClient::fromEnvironment(selectTimeout: 0.0),
);
```

- Create one adapter per process. Call `install()` before the first call and `stop()` after the last one has returned; a timer
  that still runs keeps the loop alive.
- Call `all()` and `race()` in a fiber or coroutine of the loop, as below. Elsewhere they stop the loop until they are done.
- Inside a closure of `all()` or `race()`, wait only with the SDK. `Amp\delay()`, `React\Async\await()` or a Swoole channel
  suspends the closure in a way that the SDK does not see, and it is never resumed.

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

### Another event loop

Two methods of `Dapr\Concurrency\HostDriver` connect the SDK to any loop: call `pump()` every few milliseconds while work is
pending, and tell `setWaiter()` how `all()` and `race()` should wait.

```php
use Dapr\Concurrency\HostDriver;

HostDriver::setWaiter(static function (\Closure $whenSettled): void {
    if (\Fiber::getCurrent() === null) {
        return; // not on the host loop: let all() pump the scheduler
    }

    // Hand $whenSettled a callback that resumes this fiber through the host loop (a Revolt suspension,
    // a React deferred, a Swoole channel), then suspend the fiber: the host loop keeps running.
});

// The host's periodic timer, every few milliseconds while anything is pending:
HostDriver::pump();
// and once HostDriver::isIdle() returns true, stop that timer.
```

`$whenSettled($wake)` calls `$wake` from `pump()` when the group has ended. `$wake` must resume the fiber through the loop, not
directly. If your waiter returns without waiting, the SDK waits in its own loop. `setWaiter(null)` removes it.

## Fibers of your own

An actor that calls itself through others ([reentrancy](actors.md#an-actor-that-calls-itself-through-others)) is recognized by
a token, which the closures of `all()` and `race()` inherit. A fiber that you or a library start does not. Take the token along:

```php
$context = \Dapr\Concurrency\Concurrent::capture();

$future = \Amp\async(static fn(): mixed => $context->run(
    static fn(): mixed => $client->actor->invoke('POST', $actor, 'work'),
));
```
