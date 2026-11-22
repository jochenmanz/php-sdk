---
status: todo
depends_on: []
---

# 029/01 — Add `KeyLedger::beginDeactivateHeld()` and stop `ActorRuntime` slot probing

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md) (Design **D-C**).

## Outcome

Give `KeyLedger` a `beginDeactivateHeld(Actor): ?TurnTicket` method so `ActorRuntime` never reads `ownerKeyOf()`/`slot()` and never calls `getId()`/`getType()` on an already-held actor instance.

## Completion Boundary

- Add `beginDeactivateHeld(Actor $actor): ?TurnTicket` to `src/Actors/Internal/KeyLedger.php`.
- Update `src/Actors/ActorRuntime.php` to call `beginDeactivateHeld($actor) ?? beginDeactivateInstance($actor, declaredReference(...))` and remove `deactivationFallbackReference()`'s `ownerKeyOf()`/`slot()` probing.
- Add tests in `tests/KeyLedgerTest.php` (for `beginDeactivateHeld`) and `tests/HostedActorIdentityTest.php` (a held actor whose `getId()`/`getType()` throws still deactivates cleanly).
- Verify zero calls to `ownerKeyOf(` or `->slot(` remain in `src/`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php tests/HostedActorIdentityTest.php tests/ActorScheduleHarnessTest.php && composer analyze && composer lint
```
