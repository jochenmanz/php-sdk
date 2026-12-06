# Amp v3 + Dapr PHP SDK Concurrency

Host CI check for epic [#108](https://github.com/jochenmanz/dapr-php-sdk/issues/108) (ticket
[#121](https://github.com/jochenmanz/dapr-php-sdk/issues/121)): runs the production `Dapr\Concurrency\Concurrent`,
`Scheduler`, `Context` and `DaprClient` inside an [Amp v3](https://amphp.org) (Revolt event loop) host and fails CI on
concurrency, loop-starvation, cancellation or context-propagation regressions.

## Driving `Scheduler::pump()` from Revolt

The host loop is `Dapr\Bridge\Amp\HostLoop`, the adapter in `src/Bridge/Amp`: it suspends a top-level
`Concurrent::all()` on a Revolt suspension and drives `Scheduler::get()->pump()` from a 5 ms `Revolt\EventLoop::repeat()`
(see [docs/concurrency.md](../../docs/concurrency.md#host-adapters)).

```php
// Configure the HTTP client with selectTimeout: 0.0 so curl_multi_select never blocks Revolt.
$client = \Dapr\Client\DaprClient::create(
    httpClient: \Dapr\Client\DaprHttpClient::fromEnvironment(selectTimeout: 0.0),
);

$loop = new \Dapr\Bridge\Amp\HostLoop();
$loop->install(); // once per process, before the first Concurrent::all()

try {
    $keys = \Amp\async(static fn(): array => \Dapr\Concurrency\Concurrent::all(
        static fn(): string => $client->state->get('s', 'k1')->key,
        static fn(): string => $client->state->get('s', 'k2')->key,
    ))->await();
} finally {
    $loop->stop(); // after the last call has returned
}
```

## Running it

Run these from the repository root; the host libraries are root development dependencies:

```bash
composer install
php examples/amp/run.php
php examples/amp/run.php --only=baseline,timer-driven
php examples/amp/cases.php --list
```

## Cases

| Case | Kind | What it verifies |
| --- | --- | --- |
| `baseline` | gate | 5 concurrent 0.3 s `state->get()` calls finish under 0.8 s, results in argument order, nested `Concurrent::all()`, 0 leaked handles |
| `timer-driven` | gate | 5 concurrent calls inside `Amp\async()` driven by a 5 ms Revolt timer (`selectTimeout: 0.0`); 10 ms heartbeat keeps firing, ticker stops when idle |
| `concurrent-async-groups` | gate | 3 `Amp\async()` fibers each running 5 SDK calls concurrently (15 calls) on one shared timer under 0.8 s |
| `mix-amp-delay-and-sdk` | gate | `Concurrent::all()` runs alongside `Amp\delay(0.3)` in ~0.3 s with heartbeat intact |
| `cancel-in-host-loop` | gate | 80 ms failure cancels 4 slow siblings (3 levels deep) within 0.05 s, all 5 `finally` blocks run, 4 `TaskCancelled` thrown, 0 leaked handles |
| `tokens-context` | gate | `Concurrent::all()` inherits `ReentrancyTokenContext`; `Concurrent::capture()` / `Context::run()` carries it into `Amp\async()` and restores prior state |
| `blocking-stalls-loop` | info | Plain `$client->state->get()` outside `Concurrent::all()` in 5 `async()` fibers runs serially (~1.5 s) and stalls the Revolt loop |

CI workflow: [.github/workflows/amp.yml](../../.github/workflows/amp.yml).
