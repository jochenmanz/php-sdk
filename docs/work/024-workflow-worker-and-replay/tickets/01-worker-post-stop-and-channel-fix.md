---
status: todo
depends_on: []
---

# 024/01 — Fix `TaskHubGrpcWorker` post-stop sleep, channel duplication, and stream test doubles

Spec: [024 Workflow Worker Seam & Replay Optimization](../spec.md) (Criterion **C1**).

## Outcome

Fix the live post-stop backoff sleep/throw bug in `TaskHubGrpcWorker::serve()`, deduplicate gRPC credential/channel creation with IPv6 bracketing, and collapse redundant stream test doubles (`StreamingTestWorker` / `CannedSidecarClient`) onto `ScriptedSidecarClient`.

## Completion Boundary

- In `src/Workflow/Runtime/TaskHubGrpcWorker.php`:
  - Check `$this->isStopRequested()` inside `serve()`'s `catch (\Throwable $e)` block so post-stop transient errors exit immediately without logging/backoff sleep/throwing.
  - Deduplicate `'credentials'` creation across `initializeClient()` and `createChannel()` and add IPv6 host bracketing matching `Client\Grpc\GrpcConnection`.
- Add a regression test in `tests/WorkerLifecycleTest.php` verifying that a transient send/stream error after `stop()` exits immediately with zero retry delays (`$delays === []`).
- Collapse `StreamingTestWorker` / `CannedSidecarClient` in `tests/WorkflowSidecarBoundaryTest.php` onto `ScriptedSidecarClient`.

## Contracts to Preserve

- `WorkerPhase`, `ReconnectBackoff`, `UNAUTHENTICATED`/`PERMISSION_DENIED` immediate abort, `DAPR_API_TOKEN` metadata attachment, and single-completion delivery on send failure.

## Verification

```bash
./vendor/bin/phpunit -c phpunit.xml tests/WorkerLifecycleTest.php tests/WorkflowCompletionDeliveryTest.php tests/WorkflowSidecarBoundaryTest.php tests/WorkflowWorkerSidecarCallsTest.php && composer analyze && composer lint
```
