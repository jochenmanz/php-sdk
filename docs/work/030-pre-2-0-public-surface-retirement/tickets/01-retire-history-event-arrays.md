---
status: todo
depends_on: [024/03]
---

# 030/01 — Move `HistoryEventArrays` & `FailureDetails::fromHistory()` to `tests/Mocks/` and narrow `execute()`

Spec: [030 Pre-2.0 Public Surface Retirement & Alignment](../spec.md) (Decision **D1**).

## Outcome

Make `src/Workflow/Runtime/HistoryEventMapper.php` the sole production parser for sidecar workflow history by narrowing `OrchestrationExecutor::execute()` to `list<HistoryEvent>` and moving the test-only array fixture builders (`HistoryEventArrays`, `FailureDetails::fromHistory()`) into `tests/Mocks/`.

Depends on `024/03` so `OrchestrationExecutor` edits land in priority order without conflicts.

## Completion Boundary

- Move `src/Workflow/Runtime/HistoryEventArrays.php` (and `FailureDetails::fromHistory()`) into `tests/Mocks/HistoryEventArrays.php` and update test call sites.
- Narrow `OrchestrationExecutor::execute()` to `list<HistoryEvent>` and construct the generic failure directly in `src/Workflow/Runtime/HistoryEventMapper.php` (decoupling line 118 from `FailureDetails::fromHistory([])`).
- Delete array-only contract tests; rewrite timestamp-fallback test as a typed `HistoryEvent` test; update `AGENTS.md`.

## Verification

```bash
composer dump-autoload && ./vendor/bin/phpunit -c phpunit.xml tests/OrchestrationExecutorTest.php tests/WorkflowTest.php tests/ReplayHarnessTest.php tests/HistoryEventContractTest.php && composer analyze && composer lint
```
