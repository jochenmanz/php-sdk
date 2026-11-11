# 05 Child-workflow retry policies

Spec: [B5](../spec.md#b5-retry-policies) for child workflows, [B7](../spec.md#b7-child-workflow-attempt-instance-ids),
and the child-workflow parts of completion criteria 3, 5 and 6. Open question 1 applies. If the decision differs
from the spec's default, update B7 first.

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
- Without a policy, the emitted actions are unchanged, including the instance ID.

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
  result. Use derived IDs only (open question 1).

## Verification

- Unit: as above, plus the full suite, lint and analyze.
- CI-only:
  - daprd creates a fresh child per attempt;
  - daprd records `retryParentInstanceInfo`;
  - the retry timer fires.

  The explicit-ID reuse path is unproven against daprd; record that in the commit message if it is not covered.

## Done when

Child-workflow retries, docs and the integration case are in one commit, and the unit suite is green.
