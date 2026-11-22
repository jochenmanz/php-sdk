---
status: todo
depends_on: []
---

# 030/02 — Delete `WorkflowRuntime::create()` and deprecated `Registry` aliases

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D1**).

## Outcome

Delete three pre-2.0 leftover methods (`WorkflowRuntime::create()`, `Registry::markRunning()`, `Registry::isRunning()`) while keeping `WorkflowRuntime::isRunning()` intact.

## Completion Boundary

- Delete `WorkflowRuntime::create()` from `src/Workflow/Runtime/WorkflowRuntime.php` and update the 5 test lines in `tests/WorkflowRuntimeTest.php` to use named constructor arguments.
- Delete `@deprecated` `markRunning()` and `isRunning()` from `src/Workflow/Runtime/Registry.php` and update `tests/RegistryTest.php`.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/WorkflowRuntimeTest.php tests/RegistryTest.php && composer analyze && composer lint
```
