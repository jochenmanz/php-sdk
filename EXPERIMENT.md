# Test: workflows without `yield`

**Recommendation: switch to fibers before 2.0, and support only the new style.** All six checks hold. No release has workflows yet
(1.x has none), so today nobody has to migrate from a release; after 2.0 the same change would break every workflow.

```php
function (WorkflowContext $ctx, array $order): ?Receipt {
    return $ctx->callActivity('Charge', $order, as: Receipt::class)->await();
}
```

The price: a turn takes about 10 to 25 % longer in the engine (check 4), and four rules need care in the real code (below).

This branch runs both styles through the same loop: `OrchestrationExecutor::run()` got about 20 lines, `WorkflowFiber` is new (about 115 lines). Only
here, the old `yield from $task->await()` is called `yielded()`. It is throwaway code; base is `main` at `f77afc58`.

## Results

`MAIN` is a second checkout of `f77afc58` with `composer install`. PHP 8.6.1, arm64, 4 shared cores.

| # | Check | Result | Repeat with |
| --- | --- | --- | --- |
| 1 | Random workflows of #43 | Holds: 55,000 of 55,000 the same on `main`, with `yield` here, on a fiber, and mixed | `experiment/fuzz.sh 55000 MAIN` |
| 2 | `finally` of a waiting workflow | Holds: it runs at the end of the turn, and nothing it asks for is recorded | `vendor/bin/phpunit tests/Workflow/Internal/Replay/WorkflowFiberTest.php`, `php experiment/release-edge-cases.php` |
| 3 | `await()` in a foreign fiber | Holds for `new Fiber`, `Concurrent::all()`, `Concurrent::race()` and `Amp\async()` | the same test |
| 4 | Time and memory | Acceptable, see below | `php experiment/benchmark.php 15 MAIN`, `php experiment/fiber-stack.php` |
| 5 | Types | Holds in PHPStan (level max) and Mago | `composer types` |
| 6 | Real Dapr 1.19.0 | Holds in 6 scenarios, 3 of them with a killed fiber worker | `experiment/dapr/run.sh <folder with daprd, placement, scheduler>` |

**1.** The harness is the one of #43, recovered from its thread. It compares actions, results, failures, time and patches of every turn, and
what the workflow saw. "Mixed" switches the style between executions, so each style replays histories of the other. The harness
does find mistakes: my first version failed 3 of the first 20 workflows, because `await()` kept a reference to its own fiber and
`finally` ran only at a later garbage collection.

**2.** A `finally` block that waits itself (`$ctx->callActivity('Unlock')->await()`) is the hard case. While PHP closes a fiber, it refuses to
suspend it and throws an error. That error would get into a `catch` of the workflow; in a loop that retries for ever, the worker
would hang. Simple fix: during this time `await()` returns `null`, so the block completes and PHP goes on closing. The generator style has this hang
today if `try`, `finally`, `catch` and the loop are in one function.

**3.** The message names the place and the way out (`whenAll()`). `Amp\delay()`, a future or `Fiber::suspend()` inside a workflow also gets
a clear error at that line, and the event loop does not wake the workflow afterwards. Turns run normally inside `Concurrent::all()`, as
in the worker, and inside Amp. `Concurrent::all()` inside a workflow works as long as no event loop is installed.

**4.** One turn that replays N activities, asks for the next one and waits. 15 processes per row, interleaved; median (min to max).

| N | `yield` on `main` | `yield` here | `yield from` here | fiber |
| ---: | ---: | ---: | ---: | ---: |
| 0 | 24 µs (24–27) | 56 µs (54–71) | 56 µs (52–61) | 59 µs (58–67) |
| 10 | 126 µs (125–371) | 164 µs (151–391) | 171 µs (165–450) | 183 µs (179–294) |
| 100 | 1.03 ms (1.02–1.26) | 1.10 ms (1.08–1.31) | 1.14 ms (1.12–1.55) | 1.27 ms (1.20–2.14) |
| 1000 | 10.9 ms (10.4–23.5) | 11.0 ms (10.5–17.1) | 11.3 ms (11.0–14.9) | 12.0 ms (11.8–19.3) |
| 5000 | 56.2 ms (53.9–83.8) | 57.0 ms (55.6–72.2) | 59.9 ms (56.3–122.3) | 63.0 ms (60.7–99.9) |

Each row has 75 to 15,000 timed turns (15 × 1000, 666, 166, 19, 5). The fiber costs about 35 µs per turn and 1 to 2 µs per `await()`. "Here" also starts a
fiber for generators, to find out the style. This is the engine alone: decoding, gRPC and Dapr come on top and are the same in both styles.
Peak memory of a turn: 21 KB instead of 4 KB for N = 0, the same from N = 1000 on (906 KB). Nothing is left after the turns. A waiting fiber
occupies about 17 KB in PHP and 8 KB in total resident memory more than before it started, a generator 1 KB, but only one exists at a time.

**5.** `tests/Types/workflows.php`: `await()` gives `Order|null`, `array<string, Order|null>` for `whenAll()` and so on, a helper and the workflow
function have their real return type, and a wrong one is an error. Mago, which gives `null` for every `yield from`, reports it too.

**6.** The workflow has activities, a timer, a child workflow, `whenAll()` and a `finally` that waits. I killed the worker with SIGKILL during
an activity, the timer and the child workflow, and started another. Every run completed with the same result and the same recorded steps as the
run with `yield`. An instance started with `yield` and killed was finished by a fiber worker.

## What the real code still needs

- **Code:** small. `run()` gets simpler without generators, and `WorkflowFiber` stays about as it is. `await()` loses its generator.
- **Tests and docs:** the bulk. About 450 lines with `yield` in 37 test and example files, the workflow guide, the agent skill, the changelog and
  `docs/state-machines.md`. They change mechanically: `yield $task` becomes `$task->await()`, `\Generator` the real type.
- **Users** of a 2.0 preview do the same in their workflows. Running instances continue, because the history is identical (checks 1 and 6).
- **Only the new style.** With both, `await()` cannot have one return type for both, every guide explains two ways, and a mixture fails while
  it runs. A workflow that still contains `yield` must be refused when it is registered, not when it runs: otherwise a forgotten one fails its
  running instances for good.

Rules and risks:

1. If a workflow holds its own fiber (`$me = Fiber::getCurrent()`), PHP cannot close it at the end of the turn. `finally` then runs at some later garbage
   collection, in the middle of unrelated code, and an error there can end the worker (it did in my first version). The executor now notices
   this and collects at once. That does not help if the fiber is stored outside the workflow, such as in a static property.
2. In a `finally` of a waiting workflow, `await()` returns `null`, also where the type says otherwise (`whenAll()`, `whenAny()`). Code that uses the result
   there fails, and an outer `catch` sees that. Nothing is recorded. The guide should say: do not use results in `finally`.
3. A helper with `return` inside `finally` lets the workflow run on after the turn has ended, unrecorded. With generators it stops. PHP offers no way to
   prevent this; the guide should forbid it.
4. A waiting point is less visible: any helper may wait. `await()` is the only word that marks it.
5. Under an event loop (`HostLoop`), a client call in a workflow now fails with the message of check 3. It was never allowed, but worked.
6. A fiber has a 2 MB stack instead of 8 MB: recursion through PHP's own functions (`array_map`) ends at about 1,900 levels instead of 7,900.

## Not tested

PHP 8.5, x86, Swoole, ReactPHP, Xdebug, opcache and JIT; the worker that sends turns to a web server (`HttpExecutor`); OpenTelemetry spans that a
workflow function opens itself (a new fiber does not inherit them); Psalm; a killed or restarted sidecar; Dapr with a database. The benchmark ran
next to other work on the machine, hence the high maxima. During check 6 another thread started its own Dapr on other ports.
