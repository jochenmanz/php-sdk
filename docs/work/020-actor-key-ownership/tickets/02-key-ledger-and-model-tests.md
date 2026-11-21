# 020/02 Define KeyLedger and model tests

[Spec](../spec.md). Depends on [020/01](01-deterministic-fiber-schedule-harness.md).

Create the pure synchronous `Dapr\Actors\Internal\KeyLedger` and its supporting internal value objects, enums, slot variants, and generation-bound tickets under `src/Actors/Internal/`. Do not wire `KeyLedger` into `ActorRuntime` in this ticket.

## Scope

1. **Slot variants, `Retention`, and tickets (`src/Actors/Internal/`):**
   - `Retention` enum (`Keep = 0`, `Drop = 1`, `Clear = 2`, `Poison = 3`) with `raise(self $other): self`.
   - Closed slot variants: `Activating`, `Active`, `RollingBackNested`, `Settling` (with `SettleOp::Commit | RollBack`), `Clearing`, `Evicting`.
   - Generation-bound tickets: `ActivationTicket(string $key, int $gen, ActorReference $reference, bool $clearFirst)`, `TurnTicket(string $key, int $gen, int $turnId, ActorReference $reference, Actor $actor, array $states, bool $isDeactivationTurn)`, `NestedRollbackTicket(string $key, int $gen, ActorReference $reference, Actor $actor, array $states)`, `SettleTicket(string $key, int $gen, SettleOp $op, ActorReference $reference, Actor $actor, array $states, Retention $retention)`, `ClearTicket(string $key, int $gen, ActorReference $reference, array $states)`, `EvictTicket(string $key, int $gen, ActorReference $reference)`.
2. **Synchronous transitions on `KeyLedger`:**
   - Admission & activation:
     - `admitTurn(ActorReference $reference): ActivationTicket|TurnTicket` (throws `ActorBusy` when the key is in `Activating`, `RollingBackNested`, `Settling`, `Clearing`, or `Evicting`).
     - `bindInstance(ActivationTicket $ticket, Actor $actor): ?string` (binds `$byInstance[$actor] = $ticket->key` if `$actor` is not already in `$byInstance`; if another live key holds `$actor`, leaves `$byInstance` unchanged and returns the existing holder's key so the caller can fail activation with `404` and log a critical diagnostic).
     - `succeedActivation(ActivationTicket $ticket, Actor $actor, array $states, bool $isDeactivationTurn = false): TurnTicket` (clears `$dirty[$key]` if `$ticket->clearFirst` was satisfied, transitions `Activating -> Active(turns: 1, retention: $isDeactivationTurn ? Clear : Keep)`).
     - `failActivation(ActivationTicket $ticket, bool $clearSucceeded = false): ?ClearTicket` (removes `$actor` from `$byInstance` if bound; if `$ticket->clearFirst && !$clearSucceeded`, keeps `$dirty[$key] = true`; vacates slot or returns a `ClearTicket` if cleanup is required).
   - Turn lifecycle & exclusive nested rollback (Spec Step 2):
     - `claimDeactivationHook(TurnTicket $ticket): bool` (returns `true` once per generation when `$retention` is at least `Clear` and `$hookCalled` was `false`, setting `$hookCalled = true`).
     - `leaveTurn(TurnTicket $ticket, TurnExit $exit): TurnDecision` where `TurnExit` is `Returned | Threw` and `TurnDecision` is one of:
       - `Shared` (`$turns > 1`, `$exit === Returned`, slot is `Active`, `$retention !== Poison`): decrements `$turns`.
       - `Poisoned` (`$turns > 1` while slot is `RollingBackNested` or `$retention === Poison`): decrements `$turns`, raises `$retention` to `Retention::Poison`, marks `$dirty[$key] = true`.
       - `NestedRollbackTicket` (`$turns > 1`, slot is `Active`, and `$exit === Threw` or `$ticket->isDeactivationTurn` with failed hook): decrements `$turns`, transitions `Active -> RollingBackNested` so no new turn can enter and no sibling turn can commit while `CacheInterface::reset()` runs.
       - `SettleTicket` (`$turns === 1`): decrements `$turns` to `0`, transitions to `Settling` with `SettleOp::Commit` only when `$exit === Returned && $retention !== Poison && $retention !== Drop` (i.e. `Keep` or `Clear`), and `SettleOp::RollBack` otherwise (raising `$retention` to at least `Drop` when `$exit === Threw`).
     - `finishNestedRollback(NestedRollbackTicket $ticket, bool $ok): ?SettleTicket` (if `!$ok`, marks `$dirty[$key] = true` and raises `$retention` to `Retention::Poison`; if `$turns > 0`, returns slot to `Active` and returns `null`; if `$turns === 0` because all enclosing turns left while rollback was suspended, transitions to `Settling(RollBack, $retention)` and returns `SettleTicket`).
   - Settlement & cache clearing:
     - `finishSettle(SettleTicket $ticket, bool $ok): ?ClearTicket`:
       - When `$ticket->op === Commit && $ok && $retention === Keep`: transitions `Settling -> Active(turns: 0, retention: Keep, hookCalled: false)` and returns `null`.
       - When `$ticket->op === Commit && $ok && $retention === Clear`: transitions `Settling -> Clearing` and returns `ClearTicket`.
       - When `$ticket->op === Commit && !$ok`: marks `$dirty[$key] = true`, transitions `Settling -> Clearing` (or vacates after rollback), and returns `ClearTicket` so stale cache is cleared.
       - When `$ticket->op === RollBack`: if `!$ok`, marks `$dirty[$key] = true`; if `$retention === Clear` or `$retention === Poison`, transitions `Settling -> Clearing` and returns `ClearTicket`; otherwise (`$retention === Drop`) removes `$actor` from `$byInstance`, vacates slot, and returns `null`.
     - `finishClear(ClearTicket $ticket, bool $ok): void`: removes `$actor` from `$byInstance` if present, vacates `$slots[$key]`, and sets `$dirty[$key] = true` if `!$ok` (clearing `$dirty[$key]` if `$ok`).
   - Deactivation entry points:
     - `beginDeactivateByKey(ActorReference $reference): ActivationTicket|TurnTicket` (admits a deactivation turn on an existing `Active` slot by incrementing `$turns` and raising `$retention` to `Clear`, or starts `Activating` with `$isDeactivationTurn = true`; throws `ActorBusy` if the key is in an exclusive non-`Active` phase).
     - `beginDeactivateInstance(Actor $actor, ?string $actorType, ActorReference $fallbackReference): TurnTicket|EvictTicket|UnheldLiveCollision`:
       - Looks up `$actor` in `$byInstance`.
       - If found under `$ownedKey`: if `$slots[$ownedKey]` is `Active`, increments `$turns`, raises `$retention` to `Clear`, and returns `TurnTicket`; if `$slots[$ownedKey]` is `Activating`, `RollingBackNested`, `Settling`, or `Clearing`, throws `ActorBusy` carrying that slot's `ActorReference`.
       - If `$actor` is not in `$byInstance`: checks `$fallbackKey` for `$fallbackReference`. If `$slots[$fallbackKey]` is vacant, inserts `Evicting($gen, $fallbackReference)` and returns `EvictTicket`. If `$slots[$fallbackKey]` is live (`Activating`, `Active`, `RollingBackNested`, `Settling`, `Clearing`, or `Evicting`), returns `UnheldLiveCollision` (or throws `ActorBusy` when `Evicting`) according to D4 (`011-R1` when another instance is live; `ActorBusy` when `Evicting`).
     - `finishEvict(EvictTicket $ticket, bool $ok): void`: vacates `$slots[$key]`, sets `$dirty[$key] = true` if `!$ok` (clears `$dirty[$key]` if `$ok`).
   - Non-suspending Fiber-unwind transitions (Spec Step 3):
     - `unwindActivation(ActivationTicket $ticket): void`
     - `unwindTurn(TurnTicket $ticket): void`
     - `unwindNestedRollback(NestedRollbackTicket $ticket): void`
     - `unwindSettle(SettleTicket $ticket): void`
     - `unwindClear(ClearTicket $ticket): void`
     - `unwindEvict(EvictTicket $ticket): void`
     - Every `unwind*` method is idempotent after normal completion (a ticket whose generation/step has already transitioned does nothing) and never suspends.
3. **Exhaustive unit and model tests (`tests/KeyLedgerTest.php`):**
   - Test every valid transition, stale-ticket rejection, `Retention` lattice promotion, `RollingBackNested` exclusivity (including an enclosing turn finishing while a nested rollback is suspended), `$byInstance` duplicate detection and release after `finishClear` / `Drop` / unwind, `$dirty` flag propagation into the next `ActivationTicket::$clearFirst`, and `unwind*` on every ticket type.
   - Include a small state-graph exploration test over single-key operations (`admitTurn`, `bindInstance`, `succeedActivation`, `failActivation`, `leaveTurn`, `finishNestedRollback`, `finishSettle`, `finishClear`, `beginDeactivateByKey`, `beginDeactivateInstance`, `finishEvict`, and `unwind*`) verifying the invariants at every reachable state:
     - At most one slot per key;
     - `$byInstance` bijectively matches instances held in live slots;
     - No turn is admitted while a slot is in `Activating`, `RollingBackNested`, `Settling`, `Clearing`, or `Evicting`;
     - A stale ticket never mutates a newer generation;
     - Any failed commit, failed clear/evict, or unwound post-bind ticket leaves `$dirty[$key] === true` until a subsequent `clearFirst` activation or `Evicting` clear succeeds.

## Verification

- Run `./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php`.
- Run `composer test`, `composer lint`, `composer analyze`, and `mago fmt --check`.

## Execution record

Implemented 2026-11-21 on `main` at base `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

- Created `Dapr\Actors\Internal\KeyLedger` (`src/Actors/Internal/KeyLedger.php`) and supporting internal enums (`Retention`, `SettleOp`, `TurnExit`), closed readonly slot variants (`Activating`, `Active`, `RollingBackNested`, `Settling`, `Clearing`, `Evicting`), and generation/step-bound readonly tickets and decision types (`ActivationTicket`, `TurnTicket`, `NestedRollbackTicket`, `SettleTicket`, `ClearTicket`, `EvictTicket`, `SharedTurn`, `PoisonedTurn`, `UnheldLiveCollision`).
- Added `tests/KeyLedgerTest.php` (15 tests, 13,641 assertions) covering constructor purity, canonical JSON key encoding and invalid UTF-8 rejection, `Retention` lattice laws, exclusive phase `ActorBusy` refusals, D1 duplicate instance rejection and sequential reuse, `RollingBackNested` exclusivity and enclosing-turn exit poisoning, D2/D3/D4 deactivation paths and collisions, `$dirty` -> `clearFirst` propagation and recovery, same-generation and cross-generation stale ticket rejection (`IllegalStateTransition`), all six idempotent non-suspending `unwind*()` transitions, bounded BFS single-key state-graph exploration (verifying all invariants and quiescence liveness across every reachable state), and two-key cross-isolation checks.
- Verification commands:
  - `./vendor/bin/phpunit -c phpunit.xml --testdox tests/KeyLedgerTest.php`: `OK (15 tests, 13641 assertions)`.
  - `composer test`: `OK (1412 tests, 19508 assertions)`.
  - `composer lint`, `composer analyze`, and `./vendor/bin/mago fmt --check`: clean.

