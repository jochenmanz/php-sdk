# Test: workflows without `yield`

**Recommendation: switch to fibers before 2.0, and support only the new style.** All six checks hold. No release contains workflows (1.x has
none), so before 2.0 only users of a preview must change their code.

**If 2.0 cannot wait for it:** remove today's `yield from $task->await()` from 2.0 and keep plain `yield`. The name `await()` is then free, and fibers can
come later without breaking anyone, but both styles must then live side by side until 3.0.

**The price:** cleanup code behaves differently while a workflow waits, and one rare pattern newly hangs the worker (rules 2 and 3 below).

This throwaway branch runs both styles through the same loop in `OrchestrationExecutor::run()`; `WorkflowFiber` is new. Only here, the old
generator `await()` is called `yielded()`. Base: `main` at `f77afc58`, called MAIN below (a second checkout with `composer install`).

## Results

| # | Check | Result | Repeat with |
| --- | --- | --- | --- |
| 1 | Random workflows of #43 | 55,000 of 55,000 the same on MAIN, with `yield`, on fibers, and mixed | `experiment/fuzz.sh 55000 MAIN` |
| 2 | `finally` of a waiting workflow | Holds: runs when the turn ends, nothing is recorded | `vendor/bin/phpunit tests/Workflow/Internal/Replay/WorkflowFiberTest.php`, `php experiment/release-edge-cases.php` |
| 3 | `await()` in a foreign fiber | Holds: `new Fiber`, `Concurrent::all()` and `race()`, `Amp\async()` | the same test |
| 4 | Time and memory | Acceptable, see the table | `php experiment/benchmark.php 15 MAIN`, `php experiment/fiber-stack.php` |
| 5 | Types | Holds in PHPStan (level max); spot check in Mago too | `composer types` |
| 6 | Real Dapr 1.19.0 | Holds, also after three kinds of kill | `experiment/dapr/run.sh <folder with daprd, placement, scheduler>` |

**1.** This is the harness of #43, recovered from its thread. "Mixed" changes the style every turn, so each style replays what the other recorded. It
found a real mistake in my first version (rule 1). It never waits inside `finally`, so it says nothing about rules 2 and 3.

**2.** The hard case is a `finally` that waits itself, such as `$ctx->callActivity('Unlock')->await()`. PHP refuses to suspend a fiber that it is closing,
and its error would get into a `catch` of the workflow. So `await()` returns `null` during this time, and PHP goes on closing.

**3.** The message names the way out (`whenAll()`). If something else suspends the workflow (`Amp\delay()`, a future), it gets an error at that line and fails,
even if it catches the error. Turns run normally inside `Concurrent::all()`, where the worker runs them, and inside Amp.

**4.** One turn replays N activities, asks for the next one and waits. PHP 8.6.1, arm64, 4 shared cores, 15 processes per cell, interleaved; median
(min to max).

| N (turns timed) | `yield` on MAIN | `yield from` here | fiber |
| ---: | ---: | ---: | ---: |
| 0 (15 × 1000) | 24 µs (24–26) | 58 µs (45–77) | 61 µs (57–69) |
| 10 (15 × 666) | 125 µs (124–272) | 170 µs (163–200) | 183 µs (174–390) |
| 100 (15 × 166) | 1.03 ms (1.02–1.18) | 1.14 ms (1.13–1.21) | 1.21 ms (1.20–1.29) |
| 1000 (15 × 19) | 10.6 ms (10.3–21.8) | 11.2 ms (11.0–15.0) | 12.0 ms (11.7–17.6) |
| 5000 (15 × 5) | 57.1 ms (54.7–110.7) | 59.0 ms (57.7–82.9) | 62.8 ms (61.1–84.6) |

Against MAIN, a fiber adds about 35 µs per turn and 1 to 2 µs per `await()`: more than double for a new workflow, 10 to 13 % for a long one.
This is the engine alone; decoding, gRPC and Dapr come on top in both styles. "Here" also starts a fiber for generators, to find out the style. Peak memory
of a turn is 21 instead of 4 KB for N = 0, and the same from N = 1000 on (906 KB). Nothing is left after the turns. The stack takes about 8 KB more.

**5.** `await()` gives `Order|null`, `whenAll()` an array of them; helpers and workflow functions have their real return type, and a wrong one is an
error. For `yield from`, Mago only sees `null`.

**6.** Activities, a timer, a child workflow, `whenAll()` and a `finally` that waits. The worker got a SIGKILL during an activity, the timer and the child
workflow. All runs completed with the same result and the same set of recorded steps (type and name, order not compared) as with `yield`. A fiber worker also
finished an instance that a `yield` worker had started. No kill hit a running turn on purpose.

## What the real code still needs

- **Code: small.** Without generators, `run()` gets simpler. This branch fails `composer analyze` and `bca check`, because `run()` drives both styles.
- **Tests and docs: the bulk.** About 480 lines with `yield` in tests, examples and the workflow guide (`grep -w yield`), plus the agent skill, the changelog and
  `docs/state-machines.md`. Mostly mechanical: `yield $task` becomes `$task->await()`, and `\Generator` the real type.
- **Users** of a preview do the same. Running instances continue, because the recorded history is the same.
- **Only the new style.** `await()` cannot return a value and a generator, and mixtures fail while they run. A workflow function with `yield` must be
  refused at registration; a forgotten one would otherwise fail its running instances. A forgotten `yield` in a helper stays undetected: the call does nothing.
- **Errors that nobody can swallow.** `await()` in a foreign fiber still throws an ordinary exception, which a `catch` can turn into a wrong result.

Rules for the guide, and risks:

1. **A workflow must not store its own fiber.** PHP then cannot close it. `finally` ran later, in unrelated code, and an error there ended the
   process. The executor now collects such a cycle at once, but cannot help if the fiber is stored outside the workflow.
2. **A `finally` block runs in full at the end of every turn that waits in it, unrecorded.** With generators it stops at its first `yield`. So its results are
   `null`, whatever the type says, and logs after an `await()` there repeat; `isReplaying()` guards them.
3. **What still goes wrong in `finally`:** a loop that waits until an activity says yes, inside a workflow that catches `Throwable` and retries for ever, **hangs the
   worker**. After 10,000 waits PHP's error appears, and the loop catches it. Generators hang too, but only if all of it is in one function. A `return` in the
   `finally` of a helper lets the workflow run on, unrecorded. I found no way in PHP to prevent either; the real code could end the process instead of hanging.
4. **Waiting is less visible:** any helper may wait, and only `await()` marks it.
5. **Client calls in a workflow under an event loop** (`HostLoop`) now fail. They were never allowed, but worked.

## Not tested

Swoole, ReactPHP, Xdebug, JIT; the worker that sends turns to a web server (`HttpExecutor`); OpenTelemetry spans that a workflow opens itself (a new fiber does not
inherit them); Psalm; a killed sidecar; Dapr with a database. PHP 8.5 and x86 ran only the unit tests, which include 2,000 random workflows
([CI run](https://github.com/jochenmanz/php-sdk/actions/runs/51525382911)): they pass. The run is red for two reasons: this branch has files that do not belong
into the package, and with the oldest Revolt that Composer allows, a workflow that wrongly waits for an Amp future also causes an error in the event loop.

An independent review by Claude Sonnet 5.6 said "not yet": the gain is mostly syntax and types, and the risk is in cleanup code. Its findings are fixed or listed
above. I still recommend the switch, because after 2.0 it costs every user a rewrite, or the SDK a second style.
