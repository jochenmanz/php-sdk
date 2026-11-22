---
status: todo
depends_on: [029/01]
---

# 029/02 — Add `KeyLedgerProbe`, delete 7 test-only getters, and delete `ActorActivationTest`

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md) (Design **I-C**).

## Outcome

Remove all 7 test-only read getters from production `KeyLedger` by moving reflection-based inspection into `tests/Mocks/KeyLedgerProbe.php`, and delete redundant `tests/ActorActivationTest.php` after confirming `KeyLedgerTest` covers its guard.

## Completion Boundary

- Create `tests/Mocks/KeyLedgerProbe.php` exposing the same inspection method names via reflection over `KeyLedger`'s private fields.
- Update `tests/KeyLedgerTest.php` and `tests/Mocks/ActorSchedule/BrokenGuardRuntime.php` to use `KeyLedgerProbe`.
- Delete the 7 read-only getters from `src/Actors/Internal/KeyLedger.php`.
- Verify via a temporary mutation (dropping `$openTurns` key check) that `KeyLedgerTest` fails, restore, and delete `tests/ActorActivationTest.php`.

## Verification

```bash
composer dump-autoload && ./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php tests/ActorScheduleHarnessTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
