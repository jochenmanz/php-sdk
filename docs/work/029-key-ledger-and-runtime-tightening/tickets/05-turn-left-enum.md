---
status: todo
depends_on: [029/02]
---

# 029/05 — Replace `SharedTurn` and `PoisonedTurn` markers with `TurnLeft` enum

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md).

## Outcome

Replace the two empty marker classes `SharedTurn` and `PoisonedTurn` with a single `enum TurnLeft { case Shared; case Poisoned; }`.

## Completion Boundary

- Create `src/Actors/Internal/TurnLeft.php` (`enum TurnLeft { case Shared; case Poisoned; }`).
- Update `KeyLedger.php`, `ActorRuntime.php`, and `tests/KeyLedgerTest.php` to use `TurnLeft::Shared` and `TurnLeft::Poisoned`.
- Delete `src/Actors/Internal/SharedTurn.php` and `src/Actors/Internal/PoisonedTurn.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php tests/ActorScheduleHarnessTest.php tests/HostedActorIdentityTest.php && composer analyze && composer lint
```
