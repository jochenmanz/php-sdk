---
status: todo
depends_on: [024/01]
---

# 024/02 — Extract narrow internal `TaskHubSidecar` port and collapse worker test subclasses

Spec: [024 Workflow Worker Seam & Replay Optimization](../spec.md) (Criterion **C2**).

## Outcome

Place `TaskHubGrpcWorker`'s sidecar RPCs (`hello`, `getWorkItems`, `completeOrchestratorTask`, `completeActivityTask`) behind a narrow internal `TaskHubSidecar` port (sharing `Client\Grpc` channel/status/metadata plumbing) so tests drive the real worker through one `InMemoryTaskHubSidecar` fake instead of 5 custom subclasses.

## Completion Boundary

- Introduce an `@internal` `TaskHubSidecar` interface and its production gRPC adapter under `src/Workflow/Runtime/` (accepting it optionally in `TaskHubGrpcWorker::__construct()` while keeping default construction unchanged).
- Route `TaskHubGrpcWorker` RPCs through the port with bounded unary deadlines and shared `CallMetadata`/`RpcResponse::assertStatus()`.
- Introduce one `InMemoryTaskHubSidecar` test double in `tests/Mocks/` (run `composer dump-autoload`) and migrate `tests/WorkerLifecycleTest.php`, `tests/WorkflowCompletionDeliveryTest.php`, and `tests/WorkflowWorkerSidecarCallsTest.php` off subclass overrides onto it.

## Contracts to Preserve

- Public `WorkflowRuntime` and `TaskHubGrpcWorker` constructors, `start()`, `stop()`, auth token handling, and `GrpcException` propagation.

## Verification

```bash
composer dump-autoload && ./vendor/bin/phpunit -c phpunit.xml tests/WorkerLifecycleTest.php tests/WorkflowCompletionDeliveryTest.php tests/WorkflowSidecarBoundaryTest.php tests/WorkflowWorkerSidecarCallsTest.php && composer analyze && composer lint
```
