# 04 Activity retry policies

Spec: [B5](../spec.md#b5-retry-policies) for activities, B9 rules 1 to 3 and 5, and the retry parts of B10 and
completion criteria 3, 5 and 6.

Depends on: 02 (resolver and `TaskFailedException`) and 03 (chain-level task execution ID).

## Outcome

`$ctx->callActivity($name, $input, retryPolicy: $policy)` retries failed attempts on durable timers. It gives up
exactly as B5 specifies. Every replay of every partial history allocates the same IDs.

## Contracts

- `Dapr\Workflow\Runtime\RetryPolicy` (immutable, validated, durations normalised to integer milliseconds) and
  `Dapr\Workflow\Runtime\NonRetriableException`, both as specified in B5.
- Delay formula, attempt counting, the retry-timeout clock, and the `fireAt` base all follow B5 exactly. Keep the
  delay computation in a pure, separately testable method.
- Retry timer action: name `"<activity>-retry"`, origin `activityRetry { taskExecutionId }`. The worker maps it to
  `CreateTimerAction` with `setName` and `setActivityRetry`. Plain `createTimer` and event timeouts keep their current
  origins.
- The worker sets `TaskFailureDetails.isNonRetriable = true` when an activity throws a `NonRetriableException`, or when
  an orchestrator does (for ticket 05's child workflows).
- Without a policy, the emitted actions are unchanged.

## Implementation warnings (from the ticket 03 review)

- **Chain ID.** Every attempt and the `activityRetry` timer origin must use
  `OrchestrationExecutor::taskExecutionId($firstAttemptTaskId)`, never the attempt's own sequence ID. The method
  already prefers the value history recorded on the first attempt.
- **In-flight cache.** dapr v1.19.1 keys its in-flight activity cache by activity actor ID plus `taskExecutionId`
  (`pkg/actors/targets/workflow/activity/inflight/key.go`). The actor ID is built from the instance ID and the task
  ID (`common.ActivityActorID`), so attempts that share the ID but have different task IDs should stay separate. I
  have not confirmed that. The CI case must prove that each attempt really executes, not only that the final result
  is right.
- **Empty execution ID.** When `WorkflowRequest.executionId` is empty, the derivation falls back to the instance ID
  and the sequence ID. Continue-as-new generations then get the same IDs for the same sequence IDs. dapr v1.19.1
  normally sends one (`backend/executor.go` `executionID`), so do not rely on the fallback in tests.

## Acceptance

- `RetryPolicy`:
  - every validation error in B5 throws;
  - int, float and `DateInterval` inputs normalise as specified;
  - the delay table for coefficient 2, first 1 s, cap 5 s is 1, 2, 4, 5, 5 s;
  - sub-millisecond truncation.
- Executor scenarios through the harness, from spec criterion 3:
  - success on attempt 3, with the IDs attempt 1, timer, attempt 2, timer, attempt 3;
  - exhaustion at `maxAttempts`, which throws the last attempt's `TaskFailedException`;
  - give-up via `handle`, via `isNonRetriable`, and via `retryTimeout` just inside and just outside the limit;
  - the cap;
  - `fireAt` equal to the failure turn's timestamp plus the delay;
  - histories cut after the failure, after `timerCreated`, after `timerFired` and after the next `taskScheduled`;
  - all attempts carry the same `taskExecutionId`.
- Retrying activities inside `whenAll` with interleaved failures in both orders (A then B, B then A, across separate
  turns) replay identically. Spec "Decisions" describes this case. Add a retrying activity as a `whenAny` loser that is
  yielded later.
- A `handle` that throws fails the orchestration (the exception propagates out of `execute()`).
- Worker mapping tests:
  - retry timer `name` and `activityRetry` origin;
  - `NonRetriableException` → `isNonRetriable`.
- Docs:
  - the readme Workflows section covers retry policies, `NonRetriableException` and the purity rule for `handle`;
  - `examples/workflow-worker` gains a retry workflow and its README replaces the stale `RetryWorkflow` section.
- Integration fixtures:
  - an activity fails on its first two attempts and then succeeds, counting attempts per task execution ID in the
    worker process; the test asserts the result and the attempt count;
  - an activity with `maxAttempts: 2` that always fails; the orchestrator catches `TaskFailedException` and returns
    its details;
  - an activity throwing `NonRetriableException` under a 5-attempt policy runs exactly once.

## Verification

- Unit: as above, plus the full suite, lint and analyze.
- CI-only:
  - daprd accepts and fires origin-tagged retry timers;
  - daprd keeps `taskExecutionId` stable across attempts;
  - daprd delivers `isNonRetriable` back in `TaskFailedEvent`.

## Implementation notes (for ticket 05)

- A call with a policy returns `RetryingTask` (a `Task` whose `taskId` is the first attempt's sequence ID). The
  executor treats it as one leaf: `transitionOf` hands it to `retryTransition()`, which yields the next step in
  history order (attempt failed or succeeded, or retry timer fired). `onAttemptFailed()`, `shouldRetry()` and
  `scheduleRetryAttempt()` apply it. Ticket 05 reuses the chain and adds the child-workflow attempt (instance ID,
  `retryParentInstanceInfo`) in `scheduleRetryAttempt()` and the timer origin in `onAttemptFailed()`. Both are
  activity-specific today.
- The retry timer is the new action type `createRetryTimer` (`name`, `fireAt`, `origin`, plus `taskExecutionId` for
  `activityRetry`). The worker's `match` maps it to `CreateTimerAction` with `setName` and `setActivityRetry`. Add
  `childWorkflowRetry` there. `ReplayHarness::scheduledEvent()` records it as `timerCreated`.
- A failure whose `errorType` is `NonDeterministicWorkflowException` is never retried, beyond what the spec lists.
- Sources checked at dapr/durabletask-go v0.15.1: `task/orchestrator.go` (`internalScheduleTaskWithRetries` ~534,
  `computeNextDelay` ~612, `createTimerInternal` ~646, the activity wiring ~399) and `task/activity.go`
  (`RetryPolicy.Validate` ~49). v0.15.1 never reads `isNonRetriable`.

## Done when

Activity retries, docs, example and integration cases are in one commit, and the unit suite is green.
