# 02 Typed task failures, task handles and fan-out/fan-in

Spec: [B1](../spec.md#b1-typed-task-failures), [B2](../spec.md#b2-task-results-and-identity),
[B3](../spec.md#b3-whenall-and-whenany), [B4](../spec.md#b4-resolution-order-the-replay-contract-for-b3-and-b5),
B9 rules 1, 2 and 6, and the fan-out parts of B10.

Depends on: 01 (harness).

## Outcome

Orchestrators can `yield $ctx->whenAll([...])` and `yield $ctx->whenAny([...])` over any mix of tasks, including
nested composites. Failed activities and child workflows surface as `TaskFailedException` with full failure details.
Task handles memoise their outcome.

## Contracts

- Resolution is history-ordered across the yielded tree (B4). Design the resolver so that B5 retry chains can plug in
  as tasks with internal transitions. Ticket 04 adds them, and this ticket should not need rework for that.
- `TaskFailedException` exposes failure details as readonly properties or getters (author's choice). Ticket 04's
  `handle` predicate and the README use them, so name them consistently: `errorType`, `errorMessage`, `stackTrace`,
  `isNonRetriable`, `innerFailure`, plus task name and kind.
- `TaskHubGrpcWorker::convertFailureDetails` maps `isNonRetriable` and `innerFailure` (recursively) for both
  `taskFailed` and `childWorkflowInstanceFailed`.
- Return types of the four scheduling methods become `Task` (B2).

## Acceptance

- Every B3 rule has a test:
  - key-preserving whenAll results;
  - fail-fast whenAll, which rethrows the earliest failed child's own exception, including an
    `ExternalEventTimeoutException`;
  - `whenAll([])` returns `[]` without waiting;
  - whenAny returns the winning `Task`, and a failed winner does not throw until `getResult()`;
  - `whenAny([])`, a non-`Task` element and a duplicate element each throw `\InvalidArgumentException`.
- B4 event claiming:
  - two waits for one name in one composite;
  - a whenAny event loser leaves its event for a later `waitForExternalEvent`;
  - an event that arrived before the composite was created;
  - an event that arrived in an earlier turn than a `waitForExternalEvent` with a timeout, followed by another
    scheduled task. Known defect: the wait skips its timer only while the next sequence ID is unrecorded. On the next
    replay that ID holds the follow-up task, the wait allocates a timer there, and ticket 01's detector fails the
    orchestration with a false `NonDeterministicWorkflowException`. Before ticket 01 the same replay scheduled the
    follow-up task a second time. The fix must make the skip decision replay-stable, for example by comparing the
    turn of the event with the turn that resumed the orchestrator.
- B2:
  - re-yielding a resolved task returns the memoised value or exception and consumes no second event;
  - `getResult()` before resolution throws `\LogicException`;
  - the clock and `isReplaying()` after a composite equal those of the resolving event.
- Spec criterion 3, fan-out scenarios, all run through the harness:
  - N activities completing in reverse order;
  - fail-fast with a pending sibling, and with a later sibling completion;
  - whenAny won by an activity, by a timer and by an event;
  - a loser yielded later;
  - nested whenAll inside whenAny;
  - mid-fan-out partial histories.
- `TaskFailedException` for activity and child failures carries the details. The existing
  `testFailedTaskThrowsInGenerator` still passes, since it catches `\RuntimeException`.
- Docs:
  - `readme.md` gains the `# Workflows` section (B10) with registration, the determinism rules, whenAll/whenAny and
    failures;
  - Upgrading gains the B2 entries (return types, memoised re-yield) and the compatible `TaskFailedException`
    change.
- The `WorkflowContext` class docblock's determinism contract is extended with the B9 rules that apply to
  composites and retries.
- Example: `examples/workflow-worker/worker.php` and its `README.md` gain a fan-out/fan-in workflow.
- Integration fixtures, in `tests/integration/workflow-worker.php` and `WorkflowIntegrationTest.php`:
  - a fan-out over activities that returns results keyed in input order;
  - a whenAny of an event against a timer, with one test raising the event and one letting the timer win.

## Verification

- Unit: the tests above, the harness scenarios and the full suite. `composer lint` and `composer analyze` report no
  new findings.
- CI-only: real daprd interleaving of parallel activity completions, and the event-vs-timer race.

## Done when

The fan-out behaviour, docs, example and integration cases are in one commit, and the unit suite is green.
