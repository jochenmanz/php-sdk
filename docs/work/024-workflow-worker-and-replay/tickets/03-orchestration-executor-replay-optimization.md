---
status: todo
depends_on: []
---

# 024/03 — Optimize `OrchestrationExecutor` replay path preserving determinism

Spec: [024 Workflow Worker Seam & Replay Optimization](../spec.md) (Criterion **C3**).

## Outcome

Remove dead code and avoidable allocations from the workflow replay hot path (`OrchestrationExecutor`) while strictly preserving replay determinism, sequence ID allocation order, and replay clock precedence.

## Completion Boundary

- Delete dead `OrchestrationExecutor::createTimer(int)` overload in `src/Workflow/Runtime/OrchestrationExecutor.php`.
- Defer `TaskFailedException` and `ExternalEventTimeoutException` instantiation in `OrchestrationExecutor` until the winning transition actually executes.
- Fold `startTime` extraction into a single pass while preserving exact clock precedence: the first non-null scheduled execution time across past and new history takes precedence over the first timestamped `WorkflowStarted` (never committing an earlier `WorkflowStarted` fallback before scanning for a scheduled execution time).
- Leave `src/Workflow/Runtime/HistoryEventMapper.php` untouched here (`030/01` owns retiring `FailureDetails::fromHistory()`).

## Contracts to Preserve

- Exact sequence ID allocation order, transition order, and replay clock precedence (`OrchestrationExecutor.php:782`) in `OrchestrationExecutor` (`AGENTS.md`).
- All replay determinism proofs in `tests/ReplayHarnessTest.php` and workflow unit tests.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/OrchestrationExecutorTest.php tests/WorkflowTest.php tests/ReplayHarnessTest.php tests/HistoryEventContractTest.php && composer analyze && composer lint
```
