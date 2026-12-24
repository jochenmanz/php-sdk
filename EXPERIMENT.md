# Can actor state be ordinary objects?

## Recommendation

**Yes: replace `ActorState` before 2.0.** All six checks hold, on a real Dapr too. Changes inside arrays and objects are saved; today they
are lost silently. Stored data keeps its keys and its JSON.

**The price:** the SDK loads a state object as a whole. A call that uses one of ten properties makes 10 reads instead of 1 and takes 3 to 5 ms longer.
A call that uses all ten gets faster. Every user has to change their state classes and actors.
**Keep `ActorState` if** your actors mostly use a small part of a large state, or if this migration is too much for 2.0.

**A cheaper way was tried and has gaps.** `ActorState` could hand out its values by reference and compare them when it saves (`src/Actors/TrackingState.php`).
It needs no extra reads and passes the same checks. But `$state->tags ?? []` does not see an appended tag, a mistyped property creates or
overwrites a key, and references get around declared types. It breaks subclasses that override `__get()`, so it would have to come before 2.0 as well.

## Results

An actor with the trait `PlainState` calls `$cart = $this->state(CartState::class)`. The SDK keeps the JSON of each property, compares after
the call and saves what differs (`src/Actors/Internal/TrackedState.php`, `PlainStates.php`). To repeat the checks:

```bash
vendor/bin/phpunit tests/Actors/PlainStateTest.php # checks 1 to 4 with a simulated sidecar, 32 tests
export DAPR_DIR=...      # daprd, placement and scheduler of a Dapr release, each in a folder of its name
export REDIS_SERVER=...  # a redis-server
php experiment/checks.php 10 drop # checks 1 to 4 and 6 on a real Dapr, about a minute; `keep` instead of `drop` for keepActive
php experiment/bench.php worker 200 # check 5; also: web 150, web 80 0.5, web 15 0 10000
```

Used here: Dapr 1.19.3, Redis 7.4.2, PHP 8.6.1, actors in one `ActorWorker`.

| Check | Result |
| --- | --- |
| 1. Changes inside | **Holds.** Arrays, nested objects and a mutable `DateTime` are saved. Unchanged objects write nothing, also when another SDK wrote dates and numbers in another format or with more digits than a float has. |
| 2. `unset()`, old data | **Holds, with one exception.** The key is deleted. Both versions store the same JSON and read each other's. *Exception:* today nothing checks types, so an `int` property may have stored `"many"`. Then **every** call that loads this state fails, with a message that names the property. |
| 3. Nested calls | **Holds.** The inner call sees the outer changes. After it fails, the same object has its last **saved** values, so unsaved changes of the outer call are gone too, as today. |
| 4. Write during the save | **Holds.** The call succeeds, the late write is undone, and the log has an error that names the property. Today the assignment throws. A write during an early `saveState()` is saved at the end of the call. |
| 5. Calls and time | **Acceptable for small state**, see below. |
| 6. Sidecar killed | **Holds.** 22 kills: 20 from 0 to 3 ms after the call returned, 2 while Redis was stopped. All 11 confirmed saves were in the store, and so were 7 of the 11 that failed. The store always had all changes of a call or none, the next call read what it has, and its save worked. |

Two independent reviews found three ways to lose or break data that these checks had missed: a state first loaded during a save, a rollback after a
save of unknown outcome, and a value without JSON. They are fixed and tested. Two of the three came from keeping a second copy of the store in memory,
which is the lasting risk of this design.

**Check 5.** Ten small properties, milliseconds inside the app, median (10th to 90th percentile). The versions took turns, on a machine that other
work shared. "Web" starts PHP anew for each call. With the slower Redis, one read takes about 3 ms.

| Call | reads+writes: today, new | worker, 200 runs: today | new | web, 150 runs: today | new | web, slower Redis, 80 runs: today | new |
| --- | --- | --- | --- | --- | --- | --- | --- |
| reads 1 | 1+0, 10+0 | 1.0 (0.9–1.2) | 3.9 (3.5–5.8) | 2.0 (1.8–2.5) | 5.6 (5.0–7.8) | 4.5 (4.2–5.1) | 8.4 (7.8–11.1) |
| reads 10 | 10+0, 10+0 | 6.2 (5.7–7.6) | 3.9 (3.5–5.3) | 7.3 (6.5–9.0) | 5.6 (5.1–7.5) | 32.4 (31.5–39.8) | 8.5 (8.0–11.8) |
| changes 1 | 1+1, 10+1 | 1.8 (1.6–2.3) | 4.9 (4.4–6.9) | 2.7 (2.4–3.1) | 6.6 (5.8–8.2) | 7.7 (7.4–9.1) | 12.1 (11.2–16.6) |
| changes 10 | 8+1, 10+1 | 6.3 (5.6–7.7) | 5.3 (4.8–6.9) | 7.2 (6.6–8.4) | 6.8 (6.2–8.2) | 30.0 (29.1–34.2) | 12.2 (11.6–16.9) |

With 10,000 items in one property, a call that reads **another** one takes 14 ms instead of 2 (15 runs). The way out is a second class: an actor loads only
the classes it asks for and saves them in one transaction. Keys do not contain the class name, so no stored data has to move.

## What real code still needs

**Effort.** `PlainStates` must no longer extend `ActorState`. `FileCache` is ignored so far, so an app that uses it would read from Dapr for every
call. `FakeSidecar` has no actor state yet. Removing `ActorState` touches about ten files in `src/`, 17 files with tests, the examples, the guides and the skill.

**Users must** drop `extends ActorState`, take the state from `$this->state(...)` instead of the constructor, fix types that do not fit the stored data, and
call `$this->saveState()` and `$this->rollBack()` on the actor. They must also know:

- Every change to a loaded value is saved, also `$cart->due->modify('+30 days')` that was only meant to compute a date.
- Assigning the value that was loaded writes nothing; today every assignment writes.
- After `unset($cart->count)`, reading it in the same call throws. Today it gives the default.
- Readonly properties are refused. Private ones are silently not saved, as today. So is a mistyped property: PHP only gives a deprecation notice.
- `$address = $cart->address` belongs to the state only until a rollback. Later changes to it are lost silently.
- With several PHP processes, a reentrant inner call runs in another one, and the outer call keeps the old values of all properties, today
  only of those it has used. It overwrites none that it did not change.

**To decide:** a late write is only logged here. Failing the call would report a failure although its state was saved, and a repeated call would count twice.

## Not tested

- Symfony, Laravel and PHP-DI; Amp, ReactPHP and Swoole; other stores than Redis; PHP-FPM itself; several processes at once; check 6 in "web".
- `keepActive` in the benchmark, how many connections the parallel reads open, static analysis and lint.
- `BcMath\Number`: neither version can read it back from its own JSON. Dapr itself also shortens floats: it stored `0.1234567890123` as `0.123457`, in
  actor state and normal state alike. Store decimals as strings.
