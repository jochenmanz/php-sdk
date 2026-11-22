---
status: todo
depends_on: []
---

# 030/06 — Unify `SaveStateFailure` wrapping in `ActorState::saveBatch()`

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D3**).

## Outcome

Make `ActorState::saveBatch()` the single owner of `DaprException` → `SaveStateFailure` translation so direct `$state->saveState()` calls and runtime commits share one error contract (leaving `InvalidArgumentException` and `IllegalStateTransition` unwrapped).

## Completion Boundary

- Wrap `DaprException` into `SaveStateFailure` (with `previous` set) inside `ActorState::saveBatch()` in `src/Actors/ActorState.php` and remove the redundant catch from `ActorStateManager::commit()`.
- Add tests in `tests/ActorStateTest.php` verifying that a direct `saveState()` encountering a `500` or `SidecarUnavailable` throws `SaveStateFailure` with `previous` set and retains pending operations for retry.
- Update `docs/actors.md` and `UPGRADE-2.0.md` to document that `saveState()` throws `SaveStateFailure`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/ActorStateTest.php tests/ActorPendingDeleteTest.php tests/ActorLifecycleTest.php && composer analyze && composer lint
```
