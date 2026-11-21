# 020/03 Migrate ActorRuntime to KeyLedger

[Spec](../spec.md). Depends on [020/02](02-key-ledger-and-model-tests.md).

Wire `Dapr\Actors\ActorRuntime` to delegate all key admission, activation, turn counting, nested rollback, outermost settlement, deactivation, dirty-key cache recovery, and Fiber-unwind cleanup to `KeyLedger`.

## Scope

1. **Replace per-key state tracking in `ActorRuntime` with `KeyLedger`:**
   - Replace `$activeActors`, `$activating`, `$evicting`, and `$pendingDeactivations` in `ActorRuntime` with a single `private readonly KeyLedger $ledger`.
   - Keep public signatures on `ActorRuntime` unchanged (`__construct`, `resolveActor`, `deactivateActor`, `getConfig`).
   - Validate actor registration (`config->getClassName($reference)`) and key encoding (`json_encode`, mapping `JsonException` to `NotFound` with error logging) before calling `$this->ledger`.
2. **Activation and dirty-key recovery (D1, D6, D11):**
   - When `$this->ledger->admitTurn($reference)` or `beginDeactivateByKey($reference)` returns an `ActivationTicket`:
     - Guard the ticket with a `try / finally` that calls `$this->ledger->unwindActivation($ticket)` if exited without calling `succeedActivation()` or `failActivation()`.
     - If `$ticket->clearFirst` is `true`, clear the actor's cache keys **before** calling `resolveStates()` (so `FileCache::__construct()` cannot load stale `.actor` files from a prior failed commit, failed clear, or unwound Fiber). If this pre-activation `clearActor()` throws, call `$this->ledger->failActivation($ticket, clearSucceeded: false)` and throw `NotFound` (`404`).
     - Construct the actor via `$this->factory->create(...)` and bind it with `$this->ledger->bindInstance($ticket, $actor)`. If `bindInstance()` reports an existing live holder key (D1), log a critical diagnostic via `diagnose()`, call `$this->ledger->failActivation($ticket, clearSucceeded: true)`, and throw `NotFound` (`404`).
     - Resolve `$states`, initialize `ActorTrait` helpers (`initHelpers`), and run `$actor->onActivation()`.
     - On success, call `$this->ledger->succeedActivation($ticket, $actor, $states, $isDeactivationTurn)` to receive the initial `TurnTicket`.
     - On any exception during activation, call `$this->ledger->failActivation($ticket, ...)` (running any required cache clear via `ClearTicket` in its own `try / finally` with `unwindClear`), wrap in `NotFound` (including when `onActivation()` threw `ActorBusy`), and rethrow.
3. **Turns, exclusive nested rollback, and outermost settlement (D2, D3, D5, D6, D11):**
   - Guard every `TurnTicket` with a `try / finally` that calls `$this->ledger->unwindTurn($ticket)` if the Fiber is destroyed while suspended inside the loan or `onDeactivation()`.
   - For a deactivation turn (`$ticket->isDeactivationTurn`), if `$this->ledger->claimDeactivationHook($ticket)` returns `true`, run `$actor->onDeactivation()` as the turn body (or before the deactivation callback loan completes).
   - When the turn body returns or throws, call `$decision = $this->ledger->leaveTurn($ticket, $threw ? TurnExit::Threw : TurnExit::Returned)`:
     - `Shared`: return the loan result.
     - `Poisoned`: if the turn did not already throw, throw `IllegalStateTransition` (a sibling turn's nested rollback was in flight or unwound).
     - `NestedRollbackTicket`: guard with `try / finally` (`unwindNestedRollback`), call `$this->rollBack($states)`, then call `$settleTicket = $this->ledger->finishNestedRollback($rbTicket, $ok)`. If `$settleTicket !== null` (all enclosing turns exited while rollback was suspended), execute `$this->settle($settleTicket)`. Rethrow the turn's exception.
     - `SettleTicket`: execute `$this->settle($settleTicket)` in its own `try / finally` (`unwindSettle`).
   - In `settle(SettleTicket)`:
     - For `SettleOp::Commit`: call `$this->saveState($reference, $states)`. If `saveState()` throws (either during `saveStateTransaction()` or `flushCache()`), attempt best-effort `$this->rollBack($states)` and call `$clearTicket = $this->ledger->finishSettle($settleTicket, ok: false)` (which marks the key `dirty` and transitions to `Clearing`), run `clear($clearTicket)` in `try / finally` (`unwindClear`), and rethrow the commit exception.
     - For `SettleOp::RollBack`: call `$this->rollBack($states)`, call `$clearTicket = $this->ledger->finishSettle($settleTicket, ok: $rollbackSucceeded)`, and if `$clearTicket !== null`, run `clear($clearTicket)`. If `$settleTicket->retention === Retention::Poison` and the outer turn had returned normally, throw `IllegalStateTransition` so a poisoned transaction never reports success.
4. **Unheld instance deactivation (D4):**
   - When `beginDeactivateInstance($actor, $actorType, $fallbackReference)` returns:
     - `TurnTicket`: run the deactivation turn on the owned activation as above (committing any writes made by `onDeactivation()` when the outermost turn commits, then clearing cache).
     - `EvictTicket`: guard with `try / finally` (`unwindEvict`), run `$actor->onDeactivation()`, clear cache for `$fallbackReference`, and call `$this->ledger->finishEvict($evictTicket, ok: true)` (or `finishEvict($evictTicket, ok: false)` on failure before rethrowing).
     - `UnheldLiveCollision`: run `$actor->onDeactivation()` on the unheld instance, leave the live activation and its cache untouched, and log a warning via `diagnose()` if the key is still held by another instance after the hook returns (`011-R1`).
5. **Update `tests/ActorScheduleHarnessTest.php`:**
   - Assert that Schedule S1b (nested rollback suspension while another Fiber enters or finishes a turn), Schedule S2 (single cache-clear owner), and Schedule S3 (abandoned/destroyed Fibers at activation, turn, commit, and clear checkpoints plus dirty-key recovery on the next activation) all pass with the target contract.

## Verification

- Run `./vendor/bin/phpunit -c phpunit.xml tests/ActorScheduleHarnessTest.php tests/KeyLedgerTest.php tests/ActorLifecycleTest.php`.
- Run `composer lint`, `composer analyze`, and `mago fmt --check`.

## Execution record

Implemented 2026-11-21 on `main` at base `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

- Refined `KeyLedger` (`src/Actors/Internal/KeyLedger.php`) and `tests/KeyLedgerTest.php` so `T11` raises retention to `Retention::Drop` on nested failure, `T12` commits post-rollback writes from surviving outer turns when `retention !== Retention::Poison`, `T15`–`T18` handle `Keep`, `Drop`, `Clear`, and failed commits with dirty-key marking, and `failActivation()` transitions to `Clearing` whenever `deferredClear` is set.
- Wired `ActorRuntime` (`src/Actors/ActorRuntime.php`) to `KeyLedger`:
  - Replaced `$activeActors`, `$activating`, `$evicting`, `$pendingDeactivations`, and `$turns` with `private readonly KeyLedger $ledger`.
  - Guarded every ticket (`ActivationTicket`, `TurnTicket`, `NestedRollbackTicket`, `SettleTicket`, `ClearTicket`, `EvictTicket`) with a synchronous non-suspending `finally` unwind call (`unwindActivation`, `unwindTurn`, `unwindNestedRollback`, `unwindSettle`, `unwindClear`, `unwindEvict`).
  - Added pre-activation `clearCache()` before `resolveStates()` when `ActivationTicket::$clearFirst` is true (`D6`, `D11`), duplicate instance rejection on `bindInstance()` (`D1`), deactivation as a turn with single-hook execution (`D2`, `D3`), exclusive `Evicting` and collision handling for unheld instances (`D4`), dirty marking on failed commit or failed post-commit clear (`D5`, `D11`), and diagnostic isolation via `diagnose()` (`D8`).
- Updated `tests/Mocks/ActorSchedule/BrokenGuardRuntime.php`, `tests/Mocks/ActorSchedule/ActorWorld.php`, and `tests/ActorScheduleHarnessTest.php`, flipping all open baseline gap tests to pass against the `KeyLedger`-backed runtime.
- Verification commands:
  - `./vendor/bin/phpunit -c phpunit.xml --testdox tests/KeyLedgerTest.php tests/ActorLifecycleTest.php tests/ActorScheduleHarnessTest.php`: `OK (47 tests, 14795 assertions)`.
  - `composer lint`, `composer analyze`, and `./vendor/bin/mago fmt --check`: clean.

