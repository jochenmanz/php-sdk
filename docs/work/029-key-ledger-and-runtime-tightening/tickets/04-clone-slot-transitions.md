---
status: todo
depends_on: [029/03]
---

# 029/04 — Use PHP 8.5 `clone` transitions for same-type slot copies in `KeyLedger`

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md).

## Outcome

Replace 11 verbose same-type slot constructor copies in `KeyLedger` with `clone($slot, [...])`, keeping the 3 cross-type slot transitions as explicit constructors.

## Completion Boundary

- Update `Activating`, `Active`, and `RollingBackNested` properties mutated by same-type transitions to `public public(set) readonly` so `clone($slot, [...])` from `KeyLedger` succeeds under PHP 8.5+/8.6 and Mago.
- Replace the 11 same-type slot copies in `src/Actors/Internal/KeyLedger.php` with `clone($slot, [...])`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php tests/ActorScheduleHarnessTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
