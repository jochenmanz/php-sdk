# 020/04 Enforce fresh instances and remove ambient scopes

[Spec](../spec.md). Depends on [020/03](03-migrate-runtime-to-key-ledger.md).

Complete the transition to one fresh `Actor` instance per live activation (D1), remove the ambient per-instance/per-Fiber scope stacks and obsolete internal lifecycle records, and update `ActorCallbacks::deactivate()` and the test suite to match the finalized compatibility decisions (`D1`–`D6`, `D11`).

## Scope

1. **Direct helper reference on `ActorTrait` and removal of ambient scope classes (D1):**
   - Update `ActorTrait::getActorReference()` to read `$this->reference` directly without consulting `HelperReferences`.
   - Update `ActorCallbacks::deactivate()` to call `$this->runtime->deactivateActor($actor, $reference->getActorType())` inside `resolveActor($reference, $loan)` instead of `$this->runtime->deactivateAddressed($reference, $actor)`. Because `$actor` is uniquely bound in `KeyLedger::$byInstance` to its inbound `$reference` (including raw IDs such as `Numbered/007`), `deactivateActor($actor, $reference->getActorType())` resolves the exact owning slot from `$byInstance` while preserving virtual dispatch for `ActorRuntime` subclasses that override `deactivateActor()`.
   - Remove `ActorRuntime::deactivateAddressed()`, `ActorRuntime::$turns`, and `ActorRuntime::$helperScopes`.
   - Delete obsolete internal classes from `src/Actors/Internal/`:
     - `ActorActivation.php`
     - `ActivationPhase.php`
     - `ActivationReservation.php`
     - `HelperReferences.php`
     - `PendingClearing.php`
     - `PendingDeactivation.php`
     - `ReferenceScope.php`
     - `ReservedCache.php`
     - `ReservedInstance.php`
2. **Update unit tests for the new internal types and D1–D6 dispositions:**
   - Remove `tests/ReferenceScopeTest.php` and replace `tests/ActorRuntimeRecordsTest.php` with coverage of `KeyLedger` and the surviving internal types (or fold into `tests/KeyLedgerTest.php`).
   - Update `tests/ActorActivationTest.php` and `tests/HostedActorIdentityTest.php`:
     - Replace tests that depended on one `Actor` instance being held simultaneously by two live activations (`AliasA` and `AliasB`, or `Numbered/007` and `Numbered/7` concurrently on the same PHP object) with:
       1. A test proving that when a broken/singleton `ObjectFactory` returns an instance already held by a live activation, the second activation fails with `404 ERR_ACTOR_NOT_FOUND`, logs a critical message naming the holder, and leaves the first activation and its cache intact (D1).
       2. A test proving that sequential reuse of an instance after the first activation finishes deactivating and clearing, and cloning a prototype instance for concurrent activations, both succeed (D1).
       3. Updated `D2`, `D3`, and `D4` expectations: direct `deactivateActor()` on a held instance commits state writes from `onDeactivation()`, runs `onDeactivation()` at most once per activation generation, and holds vacant keys in `Evicting` (`503 ActorBusy` to concurrent turns) when deactivating an unheld instance.

## Verification

- Run `composer dump-autoload`.
- Run `./vendor/bin/phpunit -c phpunit.xml tests/HostedActorIdentityTest.php tests/ActorActivationTest.php tests/ActorLifecycleTest.php tests/ActorScheduleHarnessTest.php tests/KeyLedgerTest.php`.
- Run `composer test`, `composer lint`, `composer analyze`, and `mago fmt --check`.

## Execution record

Implemented 2026-11-21 on `main` at base `26e500f751cee5ae6ff05e3d4914e0943b1e4dd6`.

- Updated `src/Actors/ActorTrait.php` to read `$this->reference` directly in `getActorReference()` and removed `HelperReferences`.
- Updated `src/AppCallback/ActorCallbacks.php` (`deactivate()`) to call `$this->runtime->deactivateActor($actor, $parameters['actorType'])`.
- Removed `ActorRuntime::$helperScopes`, `ActorRuntime::withHelperReference()`, and `ActorRuntime::deactivateAddressed()` from `src/Actors/ActorRuntime.php`.
- Removed the nine obsolete internal classes (`ActorActivation`, `ActivationPhase`, `ActivationReservation`, `HelperReferences`, `PendingClearing`, `PendingDeactivation`, `ReferenceScope`, `ReservedCache`, `ReservedInstance`) from `src/Actors/Internal/`, and deleted `tests/ReferenceScopeTest.php` and `tests/ActorRuntimeRecordsTest.php` (folding `CallbackLoan` unit coverage into `tests/KeyLedgerTest.php`).
- Updated `tests/ActorActivationTest.php` and `tests/HostedActorIdentityTest.php` for dispositions `D1`–`D6` and `D11`.
- Verification commands:
  - `./vendor/bin/phpunit -c phpunit.xml --testdox tests/HostedActorIdentityTest.php tests/ActorActivationTest.php tests/ActorLifecycleTest.php tests/ActorScheduleHarnessTest.php tests/KeyLedgerTest.php`: `OK (123 tests, 15566 assertions)`.
  - `composer test`: `OK (1402 tests, 20482 assertions)`.
  - `composer lint`, `composer analyze`, and `./vendor/bin/mago fmt --check`: clean.

