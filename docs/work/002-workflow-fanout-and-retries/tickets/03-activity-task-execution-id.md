# 03 Activity task execution ID

Spec: [B6](../spec.md#b6-task-execution-id), B9 rule 4, and the `getTaskExecutionId()` part of B10.

Depends on: 01. It can run before or after 02, but run it after 02 so the readme section exists.

## Outcome

Every scheduled activity carries a deterministic task execution ID on the wire, and an activity reads it through
`ActivityContext::getTaskExecutionId()`.

## Contracts

- `OrchestrationExecutor` accepts the workflow execution ID as an optional constructor argument, and the worker
  passes `WorkflowRequest.executionId`. Existing `new OrchestrationExecutor('id')` calls keep working.
- The `scheduleTask` action carries `taskExecutionId`. The worker sets `ScheduleTaskAction.taskExecutionId`.
- The worker maps `taskScheduled.taskExecutionId` into the history array. The executor prefers that value for the
  chain's first attempt (B6). Ticket 04 reuses this chain-level ID for every attempt, so expose it at the level of the
  logical call, not of the sequence ID.
- `ActivityContext` gains a trailing optional `string $taskExecutionId = ''` and `getTaskExecutionId(): string`. The
  worker fills it from `ActivityRequest.taskExecutionId`.

## Acceptance

- Derivation:
  - the same instance, execution ID and sequence ID give the same UUID-formatted ID;
  - a different execution ID, as after continue-as-new, gives a different one;
  - two activity calls in one turn get different IDs;
  - the ID is stable across replays (harness).
- A history `taskScheduled` with a non-empty `taskExecutionId` overrides the derived value.
- Worker mapping tests:
  - action → `ScheduleTaskAction.taskExecutionId`;
  - `ActivityRequest.taskExecutionId` → `ActivityContext`;
  - history `taskScheduled.taskExecutionId` → history array.
- `readme.md` (Workflows section) documents the ID as the idempotency key, stable across retries once ticket 04 lands.
  Word it so the statement is true after 04.

## Verification

- Unit: as above, plus the full suite, lint and analyze.
- CI-only: an integration activity returns `getTaskExecutionId()`. The test asserts that it is non-empty and
  UUID-shaped, which proves that daprd forwards the value.

## Done when

The ID round-trips in unit tests, the integration case is added, and the suite is green.
