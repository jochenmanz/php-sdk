# 020/05 Callback error attribution and documentation

[Spec](../spec.md). Depends on [020/04](04-enforce-fresh-instances-and-remove-ambient-scopes.md).

Attribute callback-level `404 ERR_ACTOR_NOT_FOUND` and `503 ERR_ACTOR_BUSY` exclusively through `CallbackLoan` so a `NotFound` escaping a user turn answers `500 ERR_CALLBACK_FAILED` (D7), verify that all diagnostic logging goes through `diagnose()` outside ledger transitions (D8), and update the documentation.

## Scope

1. **Callback-owned `NotFound` attribution (D7):**
   - Extend `Dapr\Actors\Internal\CallbackLoan` to record a callback-owned `NotFound` (registration lookup failure, invalid UTF-8 key `JsonException`, or activation failure for the callback's own `$reference` before the user loan runs), alongside the existing `refuse(ActorBusy)` mechanism.
   - Update `Dapr\AppCallback\ActorCallbacks::invoke()` (used by method, timer, reminder, and deactivate callbacks) to catch `NotFound` and return `404 ERR_ACTOR_NOT_FOUND` **only** when `$loan->wasNotFound($exception)` is `true` (or for `ActorCallbacks` pre-dispatch validation before `resolveActor()` is called, such as a missing reminder/timer body).
   - Any `NotFound` thrown after `$loan` begins executing (for example, a turn calling `resolveActor()` or `deactivateActor()` on an unregistered peer actor type and not catching `NotFound`), or thrown by a `resolveActor()` subclass override before delegating to the base admission check for another reference, is rethrown so `DaprAppHandler` maps it to `500 ERR_CALLBACK_FAILED`.
2. **Diagnostic isolation audit (D8):**
   - Verify that every `$this->logger->...` call in `ActorRuntime` runs inside `diagnose()` after the `KeyLedger` transition has completed, and add a regression test where a PSR-3 logger throws during activation failure, duplicate-instance rejection, and unheld-instance collision without altering the ledger state or HTTP response.
3. **Documentation updates:**
   - Update `docs/actors.md` to document the fresh-instance factory contract (one fresh `Actor` instance per live activation; singleton actor bindings in custom factories or DI containers are rejected with `404` when already active) and the direct `deactivateActor()` commit and single-hook semantics.
   - Update `AGENTS.md` under `Explicit lifecycles` to replace `ActivationPhase with ActorActivation (ActorRuntime)` with `KeyLedger`, its closed slot variants (`Activating`, `Active`, `RollingBackNested`, `Settling`, `Clearing`, `Evicting`), and `Retention` (`ActorRuntime`).

## Verification

- Run `./vendor/bin/phpunit -c phpunit.xml tests/HostedActorIdentityTest.php tests/ActorScheduleHarnessTest.php tests/KeyLedgerTest.php`.
- Run the full unit test suite (`composer test`), `composer lint`, `composer analyze`, and `mago fmt --check`.

## Execution record

Implemented 2026-11-21 on `main` at base `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

- Extended `Dapr\Actors\Internal\CallbackLoan` (`src/Actors/Internal/CallbackLoan.php`) and `LoanPhase` (`src/Actors/Internal/LoanPhase.php`) with `notFound(ActorReference $reference, NotFound $notFound)` and `wasNotFoundWith(NotFound $notFound)` so only a `NotFound` thrown for the callback's own `ActorReference` before the user loan starts is recorded as callback-owned (`D7`).
- Updated `Dapr\Actors\ActorRuntime::resolveActor()` (`src/Actors/ActorRuntime.php`) to record callback-owned `NotFound` exceptions from `inboundActivationKey()`, `registeredClass()`, and `activate()` on `CallbackLoan`.
- Updated `Dapr\AppCallback\ActorCallbacks::turn()` (`src/AppCallback/ActorCallbacks.php`) to return `404 ERR_ACTOR_NOT_FOUND` only when `$run->wasNotFoundWith($exception)` is true (or for missing public instance methods checked before `resolveActor()`), wrapping non-callback-owned `NotFound` exceptions in `CallbackFailed` (`500 ERR_CALLBACK_FAILED`).
- Audited diagnostic isolation (`D8`) across `ActorRuntime` and added `D7` and `D8` regression tests in `tests/KeyLedgerTest.php` and `tests/HostedActorIdentityTest.php`.
- Updated `docs/actors.md` and `AGENTS.md` to document the `KeyLedger` lifecycle and `D1`–`D8`, `D11` behavior.
- Verification commands:
  - `./vendor/bin/phpunit -c phpunit.xml --testdox tests/HostedActorIdentityTest.php tests/ActorActivationTest.php tests/ActorLifecycleTest.php tests/ActorScheduleHarnessTest.php tests/KeyLedgerTest.php`: `OK (129 tests, 15603 assertions)`.
  - `composer test`: `OK (1408 tests, 20519 assertions)`.
  - `composer lint`, `composer analyze`, and `./vendor/bin/mago fmt --check`: clean.

