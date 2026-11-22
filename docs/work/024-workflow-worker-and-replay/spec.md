---
status: agreed
priority: 4
depends_on: []
---

# Workflow Worker Seam, Replay Optimization & Channel Unification (Audit Tier 2)

**Source:** Cross-SDK architecture audit at revision `77ee369` (Tier 2 Ranks 8 & 11; Audit Part 4).

- [024/01 Fix TaskHubGrpcWorker post-stop sleep, channel duplication, and stream test doubles](tickets/01-worker-post-stop-and-channel-fix.md)
- [024/02 Extract narrow internal TaskHubSidecar port and collapse worker test subclasses](tickets/02-taskhub-sidecar-port.md)
- [024/03 Optimize OrchestrationExecutor replay path preserving determinism](tickets/03-orchestration-executor-replay-optimization.md)

## Problem

1. **`TaskHubGrpcWorker` post-stop bug & duplicated gRPC plumbing:** In `serve()`, a transient error after `stop()` is called does not check `isStopRequested()`, causing backoff sleep (up to 30s) or spurious throws on shutdown. Channel construction duplicates `Client\Grpc` (creating credentials twice, missing IPv6 bracketing and unary deadlines), and testing requires 5 custom `TaskHubGrpcWorker` subclasses across 4 test files.
2. **Replay-path overhead & dead code:** `OrchestrationExecutor` carries a dead `createTimer(int)` overload, eagerly allocates `TaskFailedException`/`ExternalEventTimeoutException` on non-winning branches, and makes redundant history passes for `startTime`, while `HistoryEventMapper` couples to `FailureDetails::fromHistory([])`.

## Desired Behavior & Observable Criteria

- **C1 (`024/01`):** `TaskHubGrpcWorker::serve()` checks `isStopRequested()` before backoff sleep/throw on catch; `initializeClient()`/`createChannel()` deduplicates credential creation and brackets IPv6 hosts; `StreamingTestWorker`/`CannedSidecarClient` collapse onto `ScriptedSidecarClient`.
- **C2 (`024/02`):** `TaskHubGrpcWorker` talks to the sidecar through a narrow internal `TaskHubSidecar` port (sharing `Client\Grpc` channel/metadata/status plumbing), and `WorkerLifecycleTest`, `WorkflowCompletionDeliveryTest`, and `WorkflowWorkerSidecarCallsTest` drive the real worker through a single `InMemoryTaskHubSidecar` fake instead of 5 subclasses.
- **C3 (`024/03`):** Dead `OrchestrationExecutor::createTimer(int)` is deleted, failure exceptions are allocated lazily only when the winning transition executes, and `startTime` is folded in one pass preserving exact replay clock precedence (first non-null scheduled execution time across past and new history before `WorkflowStarted`). Replay determinism is preserved (`ReplayHarnessTest`).

## Constraints & Exclusions

- **Replay determinism:** Sequence ID allocation order and transition ordering in `OrchestrationExecutor` must not change (`AGENTS.md`).
- Public `WorkflowRuntime` and `TaskHubGrpcWorker` entry points remain compatible.
- Excludes retiring legacy `HistoryEventArrays` / `FailureDetails::fromHistory` / `WorkflowRuntime::create` (covered by Tier 3-4 `architect`).
