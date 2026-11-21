# 020/01 Deterministic Fiber schedule harness

[Spec](../spec.md). No dependencies.

Build a deterministic Fiber schedule harness in `tests/Mocks/` (modeled on `tests/Mocks/ReplayHarness.php`) with controllable suspension seams for `CacheInterface` (`reset`, `flushCache`, `clearActor`), `ObjectFactory::create()`, `ActorHandler::saveStateTransaction()`, and `Actor` lifecycle hooks (`onActivation`, `onDeactivation`) and turn methods. Add `tests/ActorScheduleHarnessTest.php` to replay the representative interleavings against `ActorRuntime` at `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`:

1. **Lost writes during settlement:**
   - Schedule S1a (outermost commit window): Turn A enters `saveStateTransaction()` and suspends at a named checkpoint while Turn B attempts to enter on the same key (already guarded at `26e500f` by `ActorBusy`).
   - Schedule S1b (nested rollback window — Step 2): Outer Turn A starts nested reentrant Turn A2 on the same key; A2 throws and suspends inside `TransactionalState::rollBack()` -> `CacheInterface::reset()`, and while `reset()` is suspended, another Fiber attempts a turn or outer Turn A resumes and attempts to commit writes.
2. **Duplicate or stale cache clearing:**
   - Schedule S2: Overlapping deactivations or post-commit cache eviction suspending in `CacheInterface::clearActor()` while a concurrent operation or replacement activation runs.
3. **Abandoned Fibers (destroyed while suspended — Step 3):**
   - Schedule S3: A Fiber suspended at an activation, active turn, commit, or cache-clear checkpoint is dropped without resuming (`unset($fiber)` / garbage collection runs `finally` without `catch`), verifying whether the key remains permanently wedged in `ActorBusy` or recovers cleanly on the next turn.
4. **Broken-guard detection:**
   - Verify in a test that the harness deterministically catches a deliberately bypassed admission guard (e.g. via a test subclass or seam) so green schedules cannot pass vacuous assertions.

Touch only `tests/`. Do not modify `src/`. For any schedule that reproduces an open gap at `26e500f` (such as S1b or S3), assert the exact observed baseline behavior or mark the schedule clearly so Tickets `020/03` and `020/04` can flip those assertions to the target contract.

## Verification

- Run `composer dump-autoload` after adding classes under `tests/Mocks/` or `tests/Fixtures/`.
- Run `./vendor/bin/phpunit -c phpunit.xml tests/ActorScheduleHarnessTest.php`.
- Run `composer lint`, `composer analyze`, and `mago fmt --check`.

## Execution record

Implemented 2026-11-21 on `main` at base `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

- Added deterministic Fiber schedule engine (`tests/Mocks/ScheduleExplorer.php`) and actor runtime harness (`tests/Mocks/ActorScheduleHarness.php`) with controllable seam doubles under `tests/Mocks/ActorSchedule/` (`Seams`, `ScheduleSession`, `ActorWorld`, `SeamObjectFactory`, `SeamCache`, `SeamActor`, `SeamActorState`, `SeamSidecarTransport`, `SeamLogger`, `BrokenGuardRuntime`).
- Added `tests/ActorScheduleHarnessTest.php` (18 tests, 142 assertions):
  - Verified passing baseline schedules at `26e500f`: outermost commit settlement refusal (`011-R15`), single cache clearing across overlapping held and unheld deactivations (`011-R17`, `011-R22`, `011-R28`), and replacement activation integrity (`011-R1`, `011-R24`).
  - Characterized and pinned open baseline gaps at `26e500f`:
    1. Nested rollback suspension (`CacheInterface::reset()` inside `failTurn()`) leaves `ActivationPhase::Failed` admitting concurrent turns (`admitsTurns() === true`), losing the concurrent turn's committed write when `reset()` resumes and wipes `ActorState::$transaction`.
    2. Abandoning a suspended Fiber during `Activating` (`ObjectFactory::make()` or `Actor::onActivation()`) permanently wedges `$activating[$key]` (`ActorBusy` on all subsequent turns) because cleanup only runs in `catch` / post-`try`.
    3. Abandoning a suspended Fiber during an active turn permanently leaks `$activation->turns = 1`, preventing subsequent turns from committing and preventing deactivation from retiring the activation.
    4. Abandoning a suspended Fiber during `clearActor()` in `clearVacantCache()` or `retire()` unlocks the key via `finally`, but leaves stale persisted cache entries intact for the next activation.
  - Verified all three broken-guard mutations (`BypassSettlementAdmission`, `SkipPendingClaim`, `ClearDespiteReplacement`) deterministically fail `assertNoLostWrites()`, `assertSingleClearing()`, and `assertReplacementIntegrity()`.
- Verification commands:
  - `./vendor/bin/phpunit -c phpunit.xml --testdox tests/ActorScheduleHarnessTest.php`: `OK (18 tests, 142 assertions)`.
  - `composer lint`, `composer analyze`, and `./vendor/bin/mago fmt --check`: clean.

