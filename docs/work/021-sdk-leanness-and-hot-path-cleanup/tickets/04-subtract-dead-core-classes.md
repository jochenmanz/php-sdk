---
status: todo
depends_on: []
---

# 021/04 — Subtract dead core SDK classes

Spec: [021 SDK Leanness & Hot-Path Cleanup](../spec.md) (Criterion **C2**).

## Outcome

Delete four verified zero-caller / half-dead classes across core SDK namespaces (`FromBody`, `KeyResponse`, `DaprResponse`, `TaskOutcome`), removing the empty `src/Attributes/` directory and a misplaced cross-namespace dependency from `Client\Handlers` into `Actors\Internal`.

## Completion Boundary

- Delete `src/Attributes/FromBody.php` (and remove the empty `src/Attributes/` directory).
- Delete `src/Actors/Internal/KeyResponse.php`; inline `200` and `204` in `src/Client/Handlers/ActorHandler.php` (`getActorStateAsync`) and `tests/ActorStateTest.php`.
- Delete `src/Client/DaprResponse.php`.
- Remove `implements TaskOutcome` and `#[\Override]` on `resolution()` from `src/Workflow/Runtime/TaskFailed.php` and `src/Workflow/Runtime/TaskSucceeded.php`, delete `src/Workflow/Runtime/TaskOutcome.php`, and remove any stale mention of `TaskOutcome` from `AGENTS.md`.
- Confirm via search across `src/`, `tests/`, `examples/`, and active guides in `docs/` (excluding `docs/work/` records) that zero references to the four deleted classes remain.

## Contracts to Preserve

- `ActorHandler::getActorStateAsync()` behavior for `200`, `204`, and `4xx`/`5xx` error responses.
- Workflow task success and failure resolution through `TaskSucceeded` and `TaskFailed` (`OrchestrationExecutorTest`, `WorkflowTest`, `ReplayHarnessTest`) remains green without weakening assertions.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/ActorStateTest.php tests/OrchestrationExecutorTest.php tests/WorkflowTest.php tests/ReplayHarnessTest.php && composer analyze && composer lint && composer test
```
