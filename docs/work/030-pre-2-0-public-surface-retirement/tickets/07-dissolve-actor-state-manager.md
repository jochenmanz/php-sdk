---
status: todo
depends_on: [029/06, 030/06]
---

# 030/07 — Dissolve `ActorStateManager` into `ActorRuntime`

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D3**).

## Outcome

Delete the redundant `ActorStateManager` pass-through, route runtime commits directly through `ActorState::saveBatch()` (using `030/06`'s unified `SaveStateFailure` contract), and simplify `ActorRuntime::__construct()` to `(ActorConfig, ObjectFactory, LoggerInterface, ?ActorHandler = null)` while preserving `029/06`'s `clearRetired()` cleanup and failure behavior.

## Completion Boundary

- Move `resolveStates()` and `getCacheForActor()` into `src/Actors/ActorRuntime.php` (or a small `Actors\Internal` helper), route `ActorRuntime::runCommitSettle()` (`ActorRuntime.php:302`) directly through `ActorState::saveBatch($ticket->states)`, and delete `src/Actors/ActorStateManager.php`.
- Migrate direct `ActorStateManager::commit(...)` tests in `tests/ActorStateTest.php` (`:32`, `:50`, etc.) to `ActorState::saveBatch(...)`, preserving all assertions for batching, delete/upsert ordering, `SaveStateFailure` propagation, and retained pending state on retry.
- Update `DaprAppBuilder.php`, Symfony `services.php`, Laravel `DaprServiceProvider.php`, `examples/config.php`, `docs/actors.md` (`:86`), `UPGRADE-2.0.md` (`:169-180`), and test/harness constructor calls.

## Verification

```bash
composer analyze && composer lint && composer test
```
