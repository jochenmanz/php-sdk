# Swoole + Dapr PHP SDK Concurrency

Host CI check for epic [#108](https://github.com/jochenmanz/dapr-php-sdk/issues/108) (ticket
[#121](https://github.com/jochenmanz/dapr-php-sdk/issues/121)): runs the production `Dapr\Concurrency\Concurrent`,
`Scheduler`, `Context` and `DaprClient` inside a [Swoole](https://swoole.com) coroutine host and fails CI on
concurrency, loop-starvation, cancellation, context-propagation or curl-hook regressions.

## Driving `Scheduler::pump()` from Swoole

The host loop is `Dapr\Bridge\Swoole\HostLoop`, the adapter in `src/Bridge/Swoole`: it suspends a top-level
`Concurrent::all()` on a `Swoole\Coroutine\Channel` and drives `Scheduler::get()->pump()` from a 5 ms
`Swoole\Timer::tick()` (see [docs/concurrency.md](../../docs/concurrency.md#host-adapters)).

Swoole's curl hooks (`SWOOLE_HOOK_CURL` and, when built with native curl, `SWOOLE_HOOK_NATIVE_CURL`) break Guzzle 8 and
**must stay off**:

```php
$curlHooks = \SWOOLE_HOOK_CURL | (defined('SWOOLE_HOOK_NATIVE_CURL') ? \SWOOLE_HOOK_NATIVE_CURL : 0);
\Swoole\Coroutine::set(['hook_flags' => \SWOOLE_HOOK_ALL & ~$curlHooks]);

// selectTimeout: 0.0 so curl_multi_select never blocks the Swoole worker
$client = \Dapr\Client\DaprClient::create(
    httpClient: \Dapr\Client\DaprHttpClient::fromEnvironment(selectTimeout: 0.0),
);

$loop = new \Dapr\Bridge\Swoole\HostLoop();
$loop->install(); // once per process, before the first Concurrent::all()

try {
    $keys = null;
    \Swoole\Coroutine\run(static function () use ($client, &$keys): void {
        $keys = \Dapr\Concurrency\Concurrent::all(
            static fn(): string => $client->state->get('s', 'k1')->key,
            static fn(): string => $client->state->get('s', 'k2')->key,
        );
    });
} finally {
    $loop->stop(); // after the last call has returned
}
```

## Running it

Requirements: PHP 8.5, the `swoole` extension (6.x), and the repository's Composer dependencies:

```bash
composer install
php examples/swoole/run.php
php examples/swoole/run.php --only=baseline,timer-driven
php examples/swoole/cases.php --list
```

Without the `swoole` extension only `baseline` runs; the Swoole cases report `SKIP` and the run exits 1.

## Cases

| Case | Kind | What it verifies |
| --- | --- | --- |
| `baseline` | gate | 5 concurrent 0.3 s `state->get()` calls finish under 0.8 s, results in argument order, nested `Concurrent::all()`, 0 leaked handles |
| `timer-driven` | gate | 5 concurrent calls inside `Swoole\Coroutine\run()` (`SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_CURL`) driven by a 5 ms `Swoole\Timer::tick()` (`selectTimeout: 0.0`); curl hook asserted off, 10 ms heartbeat keeps firing, timer stops when idle |
| `concurrent-coroutines` | gate | 3 `Co\go` coroutines each running 5 SDK calls concurrently (15 calls) on one shared timer under 0.8 s |
| `cancel-in-host-loop` | gate | 80 ms failure cancels 4 slow siblings (3 levels deep) within 0.05 s, all 5 `finally` blocks run, 4 `TaskCancelled` thrown, 0 leaked handles |
| `tokens-context` | gate | `Concurrent::all()` inherits `ReentrancyTokenContext`; `Concurrent::capture()` / `Context::run()` carries it into `Co\go` coroutines (isolated per Fiber) and restores prior state |
| `blocking-stalls-loop` | info | Plain `$client->state->get()` outside `Concurrent::all()` in 5 `Co\go` coroutines runs serially (~1.5 s) and stalls the Swoole worker |
| `curl-hook-breaks-guzzle` | gate | Asserts `SWOOLE_HOOK_CURL` breaks Guzzle 8 inside a coroutine, proving the curl hook must remain disabled |

CI workflow: [.github/workflows/swoole.yml](../../.github/workflows/swoole.yml).
