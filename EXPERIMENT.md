# Can actor state be ordinary objects?

## Recommendation

**The test succeeded, but keep `ActorState` and fix it instead of replacing it before 2.0.**

Ordinary objects work: after repairs, all checks hold, on a real Dapr too. But the review of this experiment pointed at a cheaper way to stop
the silent loss that started it. `ActorState` can hand out its values by reference and compare them when it saves. Then
`$this->state->items[] = $sku` is saved as well, users change nothing, and no call reads more than today. About 100 lines
(`src/Actors/TrackingState.php`) pass the same checks.

| | Ordinary objects | `ActorState` that notices changes |
| --- | --- | --- |
| Changes inside arrays and objects | saved | saved |
| Reads for a call that uses 1 of 10 properties | 10 | 1 |
| Stored value that does not fit its type | every call fails | only code that uses it is affected |
| Users must change | every state class and actor | nothing |
| State class in a unit test | `new CartState()` | needs a handler and `init()` |
| Reads | together, other tasks go on | one by one, and they block the process |
| Has to happen before 2.0 | only the removal of `ActorState` | no |

Choose ordinary objects if the simpler model is worth the extra reads and the migration to you. They can also be added next to
`ActorState` in a 2.x release: this branch runs both side by side.

## Results for ordinary objects

An actor with the trait `PlainState` calls `$cart = $this->state(CartState::class)`. The SDK keeps the JSON of each property, compares after
the call and saves what differs (`src/Actors/Internal/TrackedState.php`, `PlainStates.php`).

Checks 1 to 4: `vendor/bin/phpunit tests/Actors/PlainStateTest.php`, 31 tests with a simulated sidecar. Checks 1 to 4 and 6 on a real Dapr:

```bash
export DAPR_DIR=...      # daprd, placement and scheduler of a Dapr release, each in a folder of its name
export REDIS_SERVER=...  # a redis-server
php experiment/checks.php 10 drop Plain  # 10 random kills, about a minute; also: keep (keepActive), Tracking (the alternative)
```

Used here: Dapr 1.19.3, Redis 7.4.2, PHP 8.6.1, actors in one `ActorWorker`.

| Check | Result |
| --- | --- |
| 1. Changes inside | **Holds.** Arrays, nested objects and a mutable `DateTime` are saved. Unchanged objects write nothing, also when another SDK wrote the dates and numbers in another format, or with more digits than a float has. |
| 2. `unset()`, old data | **Holds, with one exception.** The key is deleted, and after the save the property has its default again. Both versions store the same JSON and read each other's. *Exception:* today nothing checks types, so an `int` property may have stored `"many"`. Then **every** call that loads this state fails, with a message that names the property. |
| 3. Nested calls | **Holds.** The inner call sees the outer changes. After a failed inner call, the same object has its last **saved** values, so the outer call's unsaved changes are gone too, as today. |
| 4. Write during the save | **Holds.** The call succeeds, the late write is undone, and the log has an error that names the property. Today an assignment throws at once. A write during an early `saveState()` is saved at the end of the call. |
| 5. Calls and time | **Acceptable for small state**, see below. |
| 6. Sidecar killed | **Holds.** 22 kills: 20 from 0 to 3 ms after the call returned, 2 while Redis was stopped with the save in its queue. 11 saves were confirmed and all were in the store. Of the 11 that failed, 7 were in the store anyway. The store always had all changes of a call or none, the next call read what it has, and its save worked. The alternative: 22 kills, the same. |

The review found three defects that the checks had missed: a state that was first loaded during a save could lose its stored data, a rollback after a
save of unknown outcome wrote the old value back, and a value without JSON made the rollback fail. They are fixed and tested. All three came from keeping
a second copy of the store in memory, which is the lasting risk of this design.

### Check 5: calls to Dapr, and milliseconds inside the app

Ten small properties. Median (10th to 90th percentile) of 200 runs in the worker, 150 in "web" and 80 with the slower Redis, where one read takes
about 3 ms. The versions took turns, on a machine that other work shared. "Web" starts PHP anew for each call, as PHP-FPM does.

| Call | reads + writes: today / plain / alternative | worker: today | plain | alternative |
| --- | --- | --- | --- | --- |
| reads 1 | 1+0 / 10+0 / 1+0 | 1.0 (0.9 to 1.2) | 3.9 (3.5 to 5.8) | 1.0 (0.9 to 1.2) |
| reads 10 | 10+0 / 10+0 / 10+0 | 6.2 (5.7 to 7.6) | 3.9 (3.5 to 5.3) | 6.7 (6.0 to 8.1) |
| changes 1 | 1+1 / 10+1 / 1+1 | 1.8 (1.6 to 2.3) | 4.9 (4.4 to 6.9) | 1.8 (1.6 to 2.4) |
| changes 10 | 8+1 / 10+1 / 8+1 | 6.3 (5.6 to 7.7) | 5.3 (4.8 to 6.9) | 6.6 (5.9 to 8.0) |

| Call | web: today | plain | alternative | web, slower Redis: today | plain | alternative |
| --- | --- | --- | --- | --- | --- | --- |
| reads 1 | 2.0 (1.8 to 2.5) | 5.6 (5.0 to 7.8) | 2.0 (1.8 to 2.5) | 4.5 (4.2 to 5.1) | 8.4 (7.8 to 11.1) | 4.5 (4.2 to 5.7) |
| reads 10 | 7.3 (6.5 to 9.0) | 5.6 (5.1 to 7.5) | 7.7 (6.7 to 9.4) | 32.4 (31.5 to 39.8) | 8.5 (8.0 to 11.8) | 32.6 (31.8 to 39.6) |
| changes 1 | 2.7 (2.4 to 3.1) | 6.6 (5.8 to 8.2) | 2.8 (2.5 to 3.3) | 7.7 (7.4 to 9.1) | 12.1 (11.2 to 16.6) | 7.7 (7.5 to 9.9) |
| changes 10 | 7.2 (6.6 to 8.4) | 6.8 (6.2 to 8.2) | 7.4 (6.7 to 8.5) | 30.0 (29.1 to 34.2) | 12.2 (11.6 to 16.9) | 29.9 (29.2 to 34.8) |

`php experiment/bench.php worker 200`, `web 150`, `web 80 0.5`, `web 15 0 10000`. 

**One large property** (10,000 items, 15 runs in "web"): reading another property takes 14 ms with ordinary objects, 2 ms in the other two. Reading the
large one takes 14, today 13, and 65 ms in the alternative, which still encodes it more often than it has to. The way out for ordinary objects is a second class: an actor
loads only the classes it asks for, saves them in one transaction, and as keys do not contain the class name, no data has to move.

## What real code still needs

**For the alternative** (small): move `TrackingState` into `ActorState`, and update the actor guide, which tells users to assign whole values, and `docs/state-machines.md`.
Risk: a call that changes a nested object by accident now saves it.

**For ordinary objects** (large): `PlainStates` must no longer extend `ActorState`; `FileCache` is ignored so far, so an app that uses it would read from Dapr for every
call; `FakeSidecar` has no actor state yet. Removing `ActorState` touches about ten files in `src/`, 17 files with tests, the examples, the guides and the skill. **Users** must drop
`extends ActorState`, take the state from `$this->state(...)` instead of the constructor, fix types that do not fit the stored data, and call `$this->saveState()` and
`$this->rollBack()` on the actor. Behaviour that would surprise them:

- After `unset($cart->count)`, reading it in the same call throws "must not be accessed before initialization". Today it gives the default.
- Assigning the value that was loaded writes nothing. Today every assignment writes.
- Readonly properties are refused. Private ones are silently not saved, as today, but an "ordinary object" invites them.
- With several PHP processes, a reentrant inner call runs in another one. The outer call then keeps the old values of all properties, today
  only of those it has used. It overwrites none that it did not change.
- Loading reads all properties at the same time, each over its own connection to the sidecar.

**In both designs**, `$address = $cart->address` belongs to the state only until a rollback, and later changes to it are lost silently.

**Decision in both cases:** a late write is only logged here. Failing the call instead would report a failure although its state was saved, and a
caller that repeats it would count twice.

## Not tested

- Symfony, Laravel and PHP-DI; actors under Amp, ReactPHP or Swoole; other state stores than Redis; PHP-FPM itself; check 6 in "web".
- The alternative has 4 unit tests of its own and no independent review. Its type checks by static analysis were not run.
- `keepActive` in the benchmark, and several processes that serve the same actor.
- `BcMath\Number`: no version can read it back from its own JSON. And Dapr itself shortens floats: it stored `0.1234567890123` as `0.123457`, for actor
  and normal state alike. Store decimals as strings.
