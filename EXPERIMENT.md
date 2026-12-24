# Can actor state be ordinary objects?

## Recommendation

**Yes: replace `ActorState` before 2.0.** All checks hold, on a real Dapr too. Changes inside arrays and objects are saved, which
is the mistake that today's version makes silently. Stored data keeps its keys and its JSON.

The price is that a state object is loaded as a whole. A call that needs one of ten properties makes 10 reads instead of 1 and
takes about 5 to 7 ms longer. A call that needs all of them takes about as long as today (up to 2.4 ms longer), and gets much faster when the
state store is farther away, because the reads run at the same time. **If your actors
hold large properties that most calls do not use, this is the reason to say no**, or to split the class (see check 5).

```php
final class CartActor extends AbstractActor implements Cart
{
    use PlainState;

    public function add(string $sku): void
    {
        $cart = $this->state(CartState::class); // an ordinary class
        $cart->items[] = $sku;                  // saved when the call returns
    }
}
```

The SDK remembers the JSON of each property after loading, compares it after the call and saves what differs. The core is
`src/Actors/Internal/TrackedState.php` and `PlainStates.php`. Today's `ActorState` works unchanged next to it.

## Results

Checks 1 to 4 run in `vendor/bin/phpunit tests/Actors/PlainStateTest.php` (24 tests) and, with check 6, on a real Dapr:

```bash
export DAPR_DIR=...      # daprd, placement and scheduler of a Dapr release, each in a folder of its name
export REDIS_SERVER=...  # a redis-server
php experiment/checks.php 10       # actors are loaded for every call; about 45 seconds
php experiment/checks.php 10 keep  # actors stay in memory
```

Used here: Dapr 1.19.3, Redis 7.4.2, PHP 8.6.1, actors in one `ActorWorker`.

| Check | Result |
| --- | --- |
| 1. Changes inside | **Holds.** Arrays, nested objects and a mutable `DateTime` are saved. Unchanged objects write nothing, also when another SDK wrote the dates and numbers in another format, or with more digits than a float has. |
| 2. `unset()`, old data | **Holds, with one exception.** The key is deleted, and after the save the property has its default again. Both versions store the same JSON and read each other's. *Exception:* today nothing checks types, so an `int` property may have stored `"many"`. The plain version then rejects **every** call that loads this state, with a message that names the property; today only code that uses the property is affected. |
| 3. Nested calls | **Holds.** The inner call sees the outer changes. After a failed inner call, the same object has its last **saved** values. So the outer call's unsaved changes are gone too, exactly as today. |
| 4. Write during the save | **Holds.** The call succeeds, the late write is undone, and the log has an error that names the property. Today the late write itself throws. A write during an early `saveState()` is simply saved at the end of the call. |
| 5. Calls and time | **Acceptable**, see below. |
| 6. Real Dapr, sidecar killed | **Holds.** 42 kills: 40 from 0 to 3 ms after the call returned, and 2 while Redis was stopped with the save in its queue. 16 saves were confirmed; of the 26 that failed, 17 were in the store anyway, and 9 were not. In every case the store had either all changes of the call or none, the next call read what the store has, and its save worked. A confirmed save was never missing. |

### Check 5: reads + writes, and milliseconds inside the app

Ten small properties, median (10th to 90th percentile) of 200 runs, or 100 in the last two columns. Both versions took turns, on a
machine that other work shared.

| Call uses | reads + writes: today, plain | worker: today | worker: plain | web: today | web: plain | web, one read takes 3 ms: today | plain |
| --- | --- | --- | --- | --- | --- | --- | --- |
| no state | 0+0, 0+0 | 0.2 (0.2 to 0.3) | 0.2 (0.2 to 0.3) | 0.7 (0.6 to 1.0) | 0.8 (0.7 to 1.8) | 0.7 (0.6 to 1.1) | 0.7 (0.7 to 1.0) |
| one, reads | 1+0, 10+0 | 1.0 (0.9 to 1.4) | 6.2 (5.3 to 8.7) | 2.2 (2.0 to 5.3) | 9.3 (7.3 to 12.3) | 4.4 (4.2 to 6.2) | 9.3 (8.5 to 14.7) |
| all, reads | 10+0, 10+0 | 7.1 (6.7 to 10.2) | 6.3 (5.4 to 7.7) | 8.1 (7.6 to 16.5) | 9.1 (7.0 to 12.4) | 31.9 (31.1 to 40.8) | 9.4 (8.6 to 15.4) |
| one, changes | 1+1, 10+1 | 2.1 (1.8 to 2.8) | 7.5 (6.6 to 10.1) | 3.1 (2.8 to 7.1) | 9.9 (7.9 to 15.2) | 7.6 (7.4 to 10.3) | 12.9 (11.9 to 19.7) |
| all, changes | 8+1, 10+1 | 7.1 (6.6 to 9.1) | 7.8 (6.9 to 10.1) | 8.0 (7.5 to 15.6) | 10.4 (8.3 to 15.4) | 29.3 (28.7 to 37.8) | 13.1 (12.2 to 20.9) |

Repeat with `php experiment/bench.php worker 200`, `web 200` and `web 100 0.5`. "Web" starts PHP anew for each call, as PHP-FPM does.
In the last two columns a proxy delays Redis.

**A large property hurts.** With 10,000 items (about 400 KB) in one property, reading another one takes 16 ms instead of 2 ms
(`web 20 0 10000`, 20 runs). The way out is a second class: an actor loads only the classes it asks for, saves all of them in one
transaction, and because keys do not contain the class name, splitting a class needs no migration.

## What real code still needs

**Effort.** The experiment adds about 350 lines to `src/`. Removing `ActorState` touches ten files there, 17 files of tests that extend it, the three
examples, the actor guide, the upgrade guide, the skill and `docs/state-machines.md`. The runtime around it (`KeyLedger`, `Settlement`) stays. Open work:

- `PlainStates` extends `ActorState` as a shortcut. It has to become a class of its own.
- The cache: the experiment ignores `FileCache`, so an app that uses it would read from Dapr for every call.
- `FakeSidecar` has no actor state yet, so users could not test such an actor with it.

**Decisions for the owner**

- A late write: log it (as here), or fail the call although its state was saved? A failed call may be repeated, and then counts twice.
- After a failed inner call: drop the outer changes too (as here and today), or go back to the start of the inner call?

**Risks.** Each is a behaviour that differs from today or could surprise:

- After `unset($cart->count)`, reading it in the same call throws PHP's "must not be accessed before initialization". Today it gives the default.
- `$address = $cart->address` belongs to the state only until a rollback replaces it. Later changes to `$address` are lost silently.
- With several PHP processes, a reentrant inner call runs in another one. The outer call then has the old values of all properties, today
  only of those it has used. It overwrites none that it did not change.
- Loading opens up to ten connections to the sidecar per PHP process.
- As today, a class inside an array comes back as an array, and a write after the call has ended is lost silently.

**What users must change.** Drop `extends ActorState`, take the state from `$this->state(...)` instead of the constructor, give properties a type that fits
the stored data, and call `$this->saveState()` instead of `$this->state->saveState()`. Reading and assigning properties stays the same.

## Not tested

- Symfony, Laravel and PHP-DI; actors under Amp, ReactPHP or Swoole; state stores other than Redis; calls from several processes at once.
- PHP-FPM itself: "web" is PHP's built-in server. Check 6 ran only in the worker, not in "web".
- `keepActive` in the benchmark. The object then stays in memory, so only the first call loads it.
- `BcMath\Number`: neither version can read it back from its own JSON. Store decimals as strings.
- Dapr itself shortens floats: it stored `0.1234567890123` as `0.123457`, for actor state and normal state alike. This affects both versions.
