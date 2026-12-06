# ReactPHP + Dapr PHP SDK Concurrency

Host CI check for epic [#108](https://github.com/jochenmanz/dapr-php-sdk/issues/108) (ticket
[#121](https://github.com/jochenmanz/dapr-php-sdk/issues/121)): runs the production `Dapr\Concurrency\Concurrent`,
`Scheduler`, `Context` and `DaprClient` inside a [ReactPHP](https://reactphp.org) (`react/event-loop` + `react/async`)
host and fails CI on concurrency, loop-starvation, cancellation or context-propagation regressions.

## Driving `Scheduler::pump()` from ReactPHP

The only host-specific code lives in `ReactHost` inside [cases.php](cases.php) (nothing in `src/` depends on ReactPHP):

```php
// Configure the HTTP client with selectTimeout: 0.0 so curl_multi_select never blocks React's loop.
$client = \Dapr\Client\DaprClient::create(
    httpClient: \Dapr\Client\DaprHttpClient::fromEnvironment(selectTimeout: 0.0),
);

$timer = null;
$ensureTimer = static function () use (&$timer): void {
    if ($timer !== null) {
        return;
    }
    $timer = \React\EventLoop\Loop::addPeriodicTimer(0.005, static function () use (&$timer): void {
        $scheduler = \Dapr\Concurrency\Scheduler::get();
        $scheduler->pump();
        if ($scheduler->liveTasks() === 0 && $scheduler->inFlight() === 0 && $timer !== null) {
            \React\EventLoop\Loop::cancelTimer($timer);
            $timer = null;
        }
    });
};

\Dapr\Concurrency\Scheduler::get()->setWaiter(static function (\Closure $whenSettled) use ($ensureTimer): void {
    if (\Fiber::getCurrent() === null) {
        return; // outside a React\Async\async() fiber: fall back to the default pump loop
    }
    $deferred = new \React\Promise\Deferred();
    $whenSettled(static fn() => \React\EventLoop\Loop::futureTick(static fn() => $deferred->resolve(null)));
    $ensureTimer();
    \React\Async\await($deferred->promise());
});
```

## Running it

```bash
composer install
composer install --working-dir=examples/react
php examples/react/run.php
php examples/react/run.php --only=baseline,timer-driven
php examples/react/cases.php --list
```

## Cases

| Case | Kind | What it verifies |
| --- | --- | --- |
| `baseline` | gate | 5 concurrent 0.3 s `state->get()` calls finish under 0.8 s, results in argument order, nested `Concurrent::all()`, 0 leaked handles |
| `timer-driven` | gate | 5 concurrent calls inside `React\Async\async()` driven by a 5 ms React periodic timer (`selectTimeout: 0.0`); 10 ms heartbeat keeps firing, timer stops when idle |
| `concurrent-async-groups` | gate | 3 `React\Async\async()` fibers each running 5 SDK calls concurrently (15 calls) on one shared timer under 0.8 s |
| `mix-react-timer-and-sdk` | gate | `Concurrent::all()` runs alongside a 0.3 s React timer in ~0.3 s with heartbeat intact |
| `cancel-in-host-loop` | gate | 80 ms failure cancels 4 slow siblings (3 levels deep) within 0.05 s, all 5 `finally` blocks run, 4 `TaskCancelled` thrown, 0 leaked handles |
| `tokens-context` | gate | `Concurrent::all()` inherits `ReentrancyTokenContext`; `Concurrent::capture()` / `Context::run()` carries it into `React\Async\async()` and restores prior state |
| `blocking-stalls-loop` | info | Plain `$client->state->get()` outside `Concurrent::all()` in 5 `async()` fibers runs serially (~1.5 s) and stalls the React loop |

CI workflow: [.github/workflows/react.yml](../../.github/workflows/react.yml).
