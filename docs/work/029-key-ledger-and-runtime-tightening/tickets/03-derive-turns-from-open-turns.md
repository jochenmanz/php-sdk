---
status: todo
depends_on: [029/02]
---

# 029/03 — Derive `$turns` from `$openTurns` on `Active` and `RollingBackNested`

Spec: [029 KeyLedger & ActorRuntime Tightening](../spec.md).

## Outcome

Eliminate the synchronized `$turns` copy on `Active` and `RollingBackNested` by deriving `$turns` (`get => count($this->openTurns)`), removing 10 manual `turns:` arguments and the redundant `turns < 1` guard.

## Completion Boundary

- Convert `Active` and `RollingBackNested` from `readonly class` to `final class` with `readonly` properties and a derived `public int $turns { get => count($this->openTurns); }` hook.
- Remove manual `turns:` constructor arguments and redundant `turns < 1` checks in `src/Actors/Internal/KeyLedger.php` and `tests/KeyLedgerTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/KeyLedgerTest.php tests/ActorScheduleHarnessTest.php && composer analyze && composer lint
```
