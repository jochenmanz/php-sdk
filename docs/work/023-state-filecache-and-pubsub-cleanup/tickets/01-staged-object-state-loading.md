---
status: todo
depends_on: []
---

# 023/01 — Stage and validate object-state loads in `StateManager` before mutating

Spec: [023 State, FileCache & PubSub Cleanup](../spec.md) (Criterion **C1**).

## Outcome

Stage and hydrate all bulk state items in `StateManager` before mutating any target property or ETag map, removing `StateHelpers.php`, `DeclaredProperties::restoreDefaults()`, and `Loading`-phase magic bypasses in `TransactionalState`, while closing the partial-load corruption bug on direct `loadObject()` and second `begin()` reloads.

## Completion Boundary

- Refactor `StateManager::loadObject()` (and an internal staged-load helper for `TransactionalState`) in `src/State/StateManager.php` so all items are validated and hydrated before any property or ETag map is mutated.
- Inline `StateHelpers::getDescription()` into `StateManager` and delete `src/State/Internal/StateHelpers.php`.
- Update `src/State/TransactionalState.php` so `begin()` swaps `$this->values`, `$this->transaction`, and `$this->phase` atomically only after staging succeeds; remove the `Loading` bypasses from `assertWritable()`, `__set()`, and `__unset()`, and delete `DeclaredProperties::restoreDefaults()` from `src/State/Internal/DeclaredProperties.php`.
- Add seam tests in `tests/StateTest.php` (direct `loadObject()` partial failure leaves object & ETags untouched) and `tests/TransactionalStateTest.php` (second `begin()` reload partial failure leaves previous values/phase untouched).

## Contracts to Preserve

- Public `StateManager::loadObject()`, `StateManager::saveObject()`, `TransactionalState::begin()`, `commit()`, `rollback()`, and existing retry-after-failed-first-begin tests in `TransactionalStateTest`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/StateTest.php tests/TransactionalStateTest.php && composer analyze && composer lint
```
