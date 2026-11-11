# 05 Child-workflow retry policies

Spec: [B5](../spec.md#b5-retry-policies) for child workflows, [B7](../spec.md#b7-child-workflow-attempt-instance-ids),
and the child-workflow parts of completion criteria 3, 5 and 6. Decision 1 applies. If it changes, update B7
first.

Depends on: 04 (retry chain, `RetryPolicy`, `NonRetriableException` mapping).

## Outcome

`$ctx->callChildWorkflow($name, $input, retryPolicy: $policy)` retries a failed child as a new child instance per
attempt, with the same policy semantics as activities.

## Contracts

- Attempt instance IDs follow B7:
  - derived per attempt from the attempt's sequence ID when no ID is given;
  - an explicit ID is reused for every attempt.
- Attempts 2 and later carry `retryParentInstanceInfo { instanceID: <first attempt's instance ID> }`. The worker maps
  it with `CreateChildWorkflowAction::setRetryParentInstanceInfo`.
- Retry timer: name `"<workflow>-retry"`, origin `childWorkflowRetry { instanceId: <first attempt's instance ID> }`.
- Child failures with `isNonRetriable` (an orchestrator that threw `NonRetriableException`) are not retried.
- Without a policy, the emitted actions are unchanged, except that a generated instance ID now includes the execution
  ID (B7, review R1). An explicit ID, and the ID of a child that history already holds, are unchanged.

## Acceptance

- Harness scenarios:
  - the child fails once and then succeeds, with distinct derived IDs per attempt and `retryParentInstanceInfo` only
    on attempt 2;
  - exhaustion throws `TaskFailedException` with kind child workflow;
  - non-retriable child failure;
  - an explicit instance ID is reused;
  - partial histories mid-retry;
  - a retrying child inside `whenAll` next to a retrying activity.
- Worker mapping tests: `retryParentInstanceInfo` on the action, and the `childWorkflowRetry` timer origin.
- The readme retry subsection mentions child workflows and the instance-ID rule.
- Integration fixture: the child's first attempt fails (a non-retrying activity inside it fails on the first call,
  counted per input token in the worker process) and the parent's policy retries it to success. The test asserts the
  result. Use derived IDs only (Decision 1).

## Verification

- Unit: as above, plus the full suite, lint and analyze.
- CI-only:
  - daprd creates a fresh child per attempt;
  - daprd records `retryParentInstanceInfo`;
  - the retry timer fires.

  The explicit-ID reuse path is unproven against daprd; record that in the commit message if it is not covered.

## Implementation notes

- `callChildWorkflow(..., retryPolicy:)` returns the same `RetryingTask` as activities, with the child-only inputs
  `instanceId` (explicit, nullable) and `version`. `OrchestrationExecutor::childInstanceId($taskId, $explicit)` is the
  one place the ID rule lives: the explicit ID, else `child-<sha256(instanceId NUL executionId NUL taskId)[0..32]>`
  (review R1: continue-as-new restarts the sequence IDs under the same instance ID, so the execution ID keeps
  generations apart; an empty execution ID keeps the old `instanceId-taskId` seed, documented as a limitation in the
  readme). The rule also applies to plain, no-policy children, which is replay-safe: the executor emits a derived ID
  only for a call that history has not recorded, and never compares or re-emits the ID of a recorded child. The
  readme's Upgrading section says so. Go v0.15.1 has the same cross-generation property
  (`<parent>:<hex4(sequence)>`, `applier.go:297`, `helpers/task.go:12`) and is not copied. The first attempt's ID
  is `childInstanceId($chain->taskId, ...)`, so nothing about the chain's IDs is stored: every replay derives them.
- Attempts 2 and later add `retryParentInstanceId` to the `createChildWorkflow` action. Attempt 1 and calls without a
  policy have no such key, so their actions are unchanged. The worker maps the key to `retryParentInstanceInfo`.
- The `createRetryTimer` action carries `origin` plus either `taskExecutionId` (`activityRetry`) or `instanceId`
  (`childWorkflowRetry`). The worker's `retryTimer()` maps both.
- A child that fails with `errorType` `NonDeterministicWorkflowException` is not retried, as for activities. Spec B5
  now records the rule. The worker does not flag such a failure `isNonRetriable`, so the check is on the type.
- Sources checked at dapr/durabletask-go v0.15.1 (`a89450a`): `task/orchestrator.go` `CallChildWorkflow` ~438 (the
  first instance ID, `ctx.sequenceNumber` at the call, is the timer origin; retries use `internalCallChildWorkflow` with
  `retryParentInstanceID` = first ID), `internalScheduleTaskWithRetries` ~534, `computeNextDelay` ~612;
  `backend/runtimestate/applier.go` ~297 (the sidecar generates `parent:<hex(action id)>` when `InstanceId` is empty and
  copies `RetryParentInstanceInfo` onto `ChildWorkflowInstanceCreatedEvent`); `api/helpers/task.go` ~12. An explicit
  `WithChildWorkflowInstanceID` is copied into every attempt's action unchanged. The proto (`proto/dapr/`):
  `TimerOriginChildWorkflowRetry.instanceId` (`history_events.proto` ~171), `RetryParentInstanceInfo.instanceID`
  (`orchestration.proto` ~87), `CreateChildWorkflowAction.retryParentInstanceInfo = 7` (`orchestrator_actions.proto`).
  Difference from Go: this SDK derives generated IDs itself (`child-<hash>`), Go leaves them empty for the sidecar.

## Done when

Child-workflow retries, docs and the integration case are in one commit, and the unit suite is green.
