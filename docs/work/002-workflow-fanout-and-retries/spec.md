# 002 Workflow fan-out and retries

Status: design decided, ready for tickets. The four decisions under "Decisions (2026-11-11)" are applied throughout.
If a decision changes, update the spec and the affected tickets before starting that ticket.
Base: `dapr/php-sdk@b294b8a` on `feat/php-version-bump`, 2026-11-11.

## Problem

The workflow runtime in `src/Workflow/Runtime` runs generator orchestrators over the Dapr durabletask gRPC protocol.
`OrchestrationExecutor` re-runs the generator from the start on every turn. It resolves each yielded `Task` from replayed
history and stops at the first task that has no result yet. Activities, child workflows, timers, external events
(optionally with a timeout), continue-as-new, custom status, deterministic time and deterministic IDs work. The SDK is
missing two patterns that the other Dapr SDKs offer:

1. **Fan-out/fan-in.** An orchestrator can schedule several tasks before it yields, because `callActivity()` emits its
   action when called. It can then only await them one at a time, in code order. There is no when-all that fails on
   the first failure in history order, and no when-any ("first of an activity, a timer or an event").
2. **Retry policies.** A failed activity or child workflow throws a plain `\RuntimeException("<type>: <message>")`
   into the generator. Retrying means a hand-written loop of `createTimer()` and `callActivity()`.
   `examples/workflow-worker/README.md` documents a `RetryWorkflow` that does not exist in the example code. The
   failure details from the protocol (`isNonRetriable`, stack trace) are dropped in
   `TaskHubGrpcWorker::convertFailureDetails`.

Related findings on `b294b8a`:

- **Replay mismatches go unnoticed.** `scheduleTask()`, `createTimer()` and `scheduleChildWorkflow()` suppress the
  action for any sequence ID that history already contains, whatever its kind. If an orchestrator allocates IDs
  differently on replay, the executor treats the timer at ID 3 as "activity 3, already scheduled" and continues. Fan-out
  and retries add many more allocation paths, so a replay bug in them would go undetected in production and in tests.
- **The activity context.** It is less thin than the request suggested. `ActivityContext` already exposes the
  activity name, the workflow instance ID, the task ID and the input. It lacks the task execution ID
  (`ActivityRequest.taskExecutionId`). That ID is the idempotency key that stays the same across retry attempts,
  while the task ID changes on every attempt. The SDK never sets `ScheduleTaskAction.taskExecutionId`, so the sidecar
  delivers an empty string today. The protocol carries no attempt number for activities.

## Desired behaviour

### B1. Typed task failures

A failed activity or child workflow throws `Dapr\Workflow\Runtime\TaskFailedException` into the generator.

- It extends `\RuntimeException`, so existing `catch (\RuntimeException)` blocks still match.
- The message stays `"<errorType>: <errorMessage>"`, as today.
- It exposes the task name and the task kind (activity or child workflow). It also exposes the failure details: error
  type, error message, stack trace (nullable), `isNonRetriable`, and the inner failure (nullable, same shape).
- `TaskHubGrpcWorker` maps `stackTrace`, `isNonRetriable` and `innerFailure` from `TaskFailedEvent` and
  `ChildWorkflowInstanceFailedEvent` into the history array, so that these details reach the exception.

`ExternalEventTimeoutException` is unchanged.

### B2. Task results and identity

`Task` is the handle that every `WorkflowContext` scheduling method returns.

- Once the executor resolves a task, the result is memoised on that `Task` object. Yielding the same object again,
  directly or inside a composite, returns the same value or throws the same exception instance. It does not consume a
  second external event and does not schedule anything.
- `isCompleted()` is true once the task has a result or a failure. `isFailed()` is true for a failure.
  `getResult()` returns the value, or throws the task's exception if the task failed. Calling `getResult()` on an
  unresolved task throws `\LogicException`.
- The existing accessors `getFailureType()` and `getFailureMessage()` keep working.
- `callActivity()`, `callChildWorkflow()`, `createTimer()` and `waitForExternalEvent()` declare `Task` as their return
  type instead of `mixed`. Orchestrator code is unaffected. A subclass of `WorkflowContext` that overrides these
  methods with `mixed` stops compiling, so the change goes in Upgrading (B10).

### B3. `whenAll` and `whenAny`

```php
$tasks = [];
foreach ($input['orders'] as $id => $order) {
    $tasks[$id] = $ctx->callActivity('Ship', $order, retryPolicy: $policy);
}
$receipts = yield $ctx->whenAll($tasks);              // ['A-1' => ..., 'B-7' => ...]

$approval = $ctx->waitForExternalEvent('approved');
$deadline = $ctx->createTimer(3600);
$winner = yield $ctx->whenAny([$approval, $deadline]);
if ($winner === $deadline) { /* timed out */ } else { $data = $winner->getResult(); }
```

- `WorkflowContext::whenAll(array $tasks): Task` and `WorkflowContext::whenAny(array $tasks): Task` return composite
  tasks. A composite schedules nothing and allocates no sequence ID. Children can be any `Task`: activities, child
  workflows, timers, external-event waits (with or without a timeout), retrying tasks (B5), and other composites
  (nesting).
- A non-`Task` element throws `\InvalidArgumentException` at the call. The same `Task` object twice in one array also
  throws `\InvalidArgumentException`.
- **whenAll** resolves to an array that has the input's keys in the input's order, each mapped to that child's result.
  It fails fast. If any child has failed by the point it is resolved (B4), whenAll fails with the exception of the
  failed child whose failure comes earliest in history order. The child's exception is rethrown unchanged:
  `TaskFailedException`, or `ExternalEventTimeoutException` for an event wait with a timeout. Siblings that are still
  pending stay pending and are ignored unless yielded later. `whenAll([])` resolves to `[]` without waiting.
- **whenAny** resolves to the child `Task` object that resolved first in history order, whether it succeeded or
  failed. whenAny itself never throws a child's failure; the caller gets it from `$winner->getResult()`. Losers stay
  pending, and yielding one later continues it. `whenAny([])` throws `\InvalidArgumentException`.
- After a composite resolves, `getCurrentDateTime()` and `isReplaying()` reflect the history event that resolved it,
  just as they do for a single task today.

### B4. Resolution order (the replay contract for B3 and B5)

Each history event the executor folds in gets a position (`order`). Positions follow the order of `pastEvents` and
then `newEvents`, after suspend buffering. This is the existing `nextHistoryOrder`.

- A leaf task's resolution point is the position of its completion or failure event. For an event wait, it is the
  position of the matched `eventRaised`, or of the timeout timer's `timerFired`, whichever comes first.
- External-event matching:
  - Events are matched FIFO per name, as today.
  - Inside a composite, unresolved event waits claim raised events in depth-first child order.
  - A wait consumes its event only if the wait resolves at or before the point where the yielded root resolves. A
    whenAny loser that never resolved leaves its event available to later waits. This matches the existing behaviour
    where a timed-out wait leaves a later event available.
  - **Early events (timer skip).** A timed `waitForExternalEvent` skips its timeout timer when an unclaimed event is
    already in history at the point where the orchestrator reaches the wait. Unclaimed means not consumed by an
    earlier wait and not claimed by an earlier early wait that is still pending. The decision uses history order
    only, never delivery markers, isReplaying() or whether a later task now holds the next sequence ID:
    - Let *n* be the sequence ID the wait would take, and *E* the next unclaimed event of that name.
    - The wait is early if no event is recorded at *n*, or if *E* is positioned before the event recorded at *n*.
    - Otherwise it is not early and takes a timer at *n*.

    On the first run nothing is recorded at *n* yet, so the wait is early exactly when an unclaimed event exists. Every
    record at *n* is appended after the events the first run saw (*E<sub>k</sub>* before *S<sub>k</sub>*), so on
    replay *E* precedes it exactly when the wait was early. An event raised after the wait was reached follows the
    wait's own timer, so the timer stays.

    **Scope of the invariant.** History order is preserved in normal turns, version stalls, suspend/resume and
    continue-as-new. It is not preserved in histories rebuilt by the workflow rerun API. At dapr/dapr v1.19.1
    (`cfb5ee0`), rerun holds back the scheduling events (`TaskScheduled`, `TimerCreated`,
    `ChildWorkflowInstanceCreated`) and appends them after the copied `EventRaised` events (`orchestrator/fork/fork.go`
    ~136–182, `orchestrator/rerun.go` ~125–155). A rerun instance can therefore show an event before the timer that
    originally preceded it. Rerunning a workflow that uses timed external-event waits may then fail with
    `NonDeterministicWorkflowException`, or take a different early/timeout decision than the original run. This SDK
    attempts no fallback: the reordered history no longer carries the information needed to recover the original
    decision.

    Two further facts, both outside this ticket:
    - After continue-as-new, carried-over events are FIFO per event name, but the order across names may differ from
      the order in which the previous generation received them.
    - The first-turn partial-dispatch path (`orchestrator/run.go` ~422–425 and ~736–769) may duplicate an
      `EventRaised` on retry. Whether it is publicly reachable is unconfirmed. Follow-up.
- A retrying task (B5) has internal transitions: attempt failed, retry timer created, retry timer fired, next attempt
  scheduled. It resolves when an attempt succeeds or when the policy gives up.
- When the generator yields a task, the executor processes every pending transition and resolution in the yielded
  tree in ascending history position, across all children. It stops as soon as the yielded root is resolved. Tasks
  outside the yielded tree are not advanced. A retrying task that is never awaited makes no further attempts, as in
  durabletask-go.
- whenAll resolves at the first child failure, or at the last child success. whenAny resolves at its first resolved
  child. Two different events never share a position, but two children can resolve at the same one when they
  overlap: a composite that wraps another child resolves with it, as in `whenAny([$a, $ctx->whenAll([$a])])`. Ties
  go to the earliest child in input array order, so that example returns `$a`, and `[$wrapped, $a]` returns
  `$wrapped`. A whenAll tie is unobservable: overlapping failed children carry the same exception instance and the
  same resolution.

### B5. Retry policies

```php
$policy = new RetryPolicy(
    maxAttempts: 5,
    firstRetryInterval: 1,          // seconds; int|float|DateInterval
    backoffCoefficient: 2.0,
    maxRetryInterval: 30,
    retryTimeout: 300,
    handle: static fn (TaskFailedException $e): bool => $e->errorType !== InvalidOrder::class,
);
$result = yield $ctx->callActivity('Charge', $order, retryPolicy: $policy);
$child  = yield $ctx->callChildWorkflow('Fulfil', $order, retryPolicy: $policy);
```

**Value object.** `Dapr\Workflow\Runtime\RetryPolicy` is immutable. The constructor validates its arguments and throws
`\InvalidArgumentException` for any of these:

- `maxAttempts < 1`;
- `firstRetryInterval <= 0`;
- `backoffCoefficient < 1`;
- a `maxRetryInterval` or `retryTimeout` that is not null and `<= 0`;
- a `DateInterval` with a non-zero year or month (ambiguous length) or with `invert` set.

Durations are normalised to whole milliseconds, truncating. Numbers mean seconds.

**API.** `callActivity()` and `callChildWorkflow()` gain an optional trailing `?RetryPolicy $retryPolicy = null`.
Without a policy, behaviour and the emitted actions are exactly what they are today, with one exception: a generated
child instance ID now includes the execution ID (B7). A child that history already holds keeps its recorded ID.

**Attempt and give-up.**

- `maxAttempts` counts the first execution: 3 means at most three executions.
- After attempt `n` fails (n starting at 1), the chain gives up and the task fails with attempt `n`'s
  `TaskFailedException` in any of these cases:
  - `n >= maxAttempts`;
  - the failure has `isNonRetriable = true`;
  - `handle` returns false;
  - the retry timeout has expired.
- Otherwise the chain retries after `delay(n)`.

**Delay.** `delay(n) = min(firstRetryInterval × backoffCoefficient^(n−1), maxRetryInterval)`, truncated to whole
milliseconds. With no `maxRetryInterval` there is no cap. This is the same arithmetic as durabletask-go
`computeNextDelay` with its 0-based `retryCount`, and durabletask-python `compute_next_delay` with its 1-based
`_attempt_count`.

**Retry timeout.** The start time is the orchestration time (`getCurrentDateTime()`) when `callActivity()` or
`callChildWorkflow()` was called. The decision time is the orchestration time of the turn in which attempt `n`'s
failure was delivered (that event's turn timestamp, as `advanceClock` uses). The timeout has expired when
`decision time > start + retryTimeout`. This uses orchestration time, as durabletask-go does, and never wall-clock
time. durabletask-python uses `datetime.utcnow()`, which is not replay-safe.

**Mechanics** (all sequence IDs come from the existing counter):

- Each retry is a durable timer followed by a new attempt with a new sequence ID.
- The retry timer is a `createRetryTimer` action (a separate action type, so plain `createTimer` actions stay
  unchanged) with the fields `taskId`, `name`, `fireAt = decision time + delay(n)`, `origin` (`activityRetry` or
  `childWorkflowRetry`) and the origin's value: `taskExecutionId` for an activity, `instanceId` for a child workflow.
  The worker maps it to a `CreateTimerAction`.
- **Supported bound.** `fireAt` must be representable as a protobuf Timestamp, which ends at
  `9999-12-31T23:59:59.999999999Z`. If `decision time + delay(n)` lies after it, the chain gives up with attempt
  `n`'s `TaskFailedException`, exactly as for the other give-up cases. The check runs after `n >= maxAttempts`,
  `isNonRetriable`, `handle` and the retry timeout, and uses integer seconds, so a delay of `PHP_INT_MAX` ms cannot
  overflow. Giving up was chosen over clamping because a timer that far out never fires, so a clamped chain would
  hang the instance and hide the failure, and daprd's behaviour for such a timer cannot be tested here.
- On the wire the timer has `name = "<activity or workflow name>-retry"` and an origin:
  - `activityRetry { taskExecutionId }` for an activity;
  - `childWorkflowRetry { instanceId }` for a child workflow, where `instanceId` is the first attempt's instance ID.

  durabletask-go v0.16.0 sets the same name and origins.
- When the timer fires, the next attempt is scheduled:
  - An activity attempt carries the chain's task execution ID (B6).
  - A child-workflow attempt gets its own instance ID (B7). Attempts 2 and later carry `retryParentInstanceInfo`
    with the first attempt's instance ID.

**Predicate.** `handle` is an optional `\Closure(TaskFailedException): bool` that defaults to "retry". It runs during
replay, so it must be a pure function of the exception (B9). An exception thrown by `handle` propagates out of the
executor and fails the orchestration.

**Non-retriable failures.** An activity or child orchestrator can throw `Dapr\Workflow\Runtime\NonRetriableException`
(extends `\RuntimeException`) to stop retries. When an activity or orchestrator throws a `NonRetriableException`
(including subclasses), the worker sets `TaskFailureDetails.isNonRetriable = true`. Any failure with that flag is never
retried, whatever the policy says. durabletask-go v0.16.0 ignores the flag and durabletask-python checks only an
`errorType` named `NonRetryableError`. Microsoft durabletask-go honours the flag, and it is part of the protocol.

**Replay-check failures.** A failure whose `errorType` is `NonDeterministicWorkflowException` is never retried, for
activities and child workflows alike, and it is checked before `handle`. The worker does not flag such a failure
`isNonRetriable`, so a child that failed its replay check reaches the parent as an ordinary error with that type. It
means the workflow code is incompatible with running instances' history, which a retry does not address.

### B6. Task execution ID

- Every activity call has a task execution ID. All attempts of a retrying activity share it, while the task ID differs
  per attempt. The ID is sent as `ScheduleTaskAction.taskExecutionId`, and the activity reads it with
  `ActivityContext::getTaskExecutionId(): string`, which the worker fills from `ActivityRequest.taskExecutionId`.
- Derivation:
  - If history has a `taskScheduled` event for the chain's first attempt with a non-empty `taskExecutionId`, use that
    value. durabletask-go also refreshes the ID from history, which keeps reruns and old histories consistent.
  - Otherwise derive it deterministically from the instance ID, the execution ID (from `WorkflowRequest.executionId`,
    so that continue-as-new generations differ), and the first attempt's sequence ID. Format it as a UUID string. It
    must never be random or based on wall-clock time.
- `ActivityContext` gains the value as a trailing optional constructor argument (default `''`), so existing
  constructions keep working. `getTaskExecutionId()` returns `''` for requests that carry none.
- No other `ActivityContext` additions. The protocol carries no attempt number, and the name, instance ID and task ID
  are already exposed.

### B7. Child-workflow attempt instance IDs

- No explicit instance ID: each attempt's ID is derived from that attempt's sequence ID as
  `child-<sha256(instanceId NUL executionId NUL taskId)[0..32]>`. Every attempt gets a distinct, replay-stable ID.
  The execution ID (`WorkflowRequest.executionId`, as for B6) is part of the seed because continue-as-new restarts the
  sequence IDs under the same instance ID, and a later generation would otherwise address the children of an earlier
  one. This applies to child workflows without a retry policy too (a change from the first rule,
  `child-<sha256(instanceId-taskId)[0..32]>`, which is listed under Upgrading). With an empty execution ID the original
  rule stays, and generations are not told apart.
- The timer origin and `retryParentInstanceInfo` use the same rule for the first attempt's sequence ID, so a
  generation's whole chain refers to its own first attempt.
- Replay safety: the executor emits a derived ID only for a call that history has not recorded yet, and never compares
  or re-emits the ID of a recorded child. In-flight instances keep the IDs of children they already created.
- Go (durabletask-go v0.15.1) derives `<parentInstanceID>:<hex4(sequence number)>` in the sidecar
  (`backend/runtimestate/applier.go:297`, `api/helpers/task.go:12`). It has no execution ID in the rule and restarts the
  sequence numbers per execution, so it has the same cross-generation property. This SDK does not copy it.
- Explicit `$instanceId` with a retry policy: every attempt reuses that ID, as durabletask-go does (Decision 1).
- Risk: the chain assumes the execution ID is the same on every turn of a generation. If it were present on some
  turns and empty on others, the first-attempt ID behind the timer origin and the `retryParentInstanceInfo` links would
  differ from the ID the first attempt was created with. Dapr v1.19.1 sends it whenever the request carries
  `executionStarted`, and this SDK always receives full history. Hardening follow-up: prefer the instance ID that
  history recorded for the first attempt, as B6 does for the task execution ID.

### B8. Replay mismatch detection

- The executor records the kind of each scheduled history event: activity name, child-workflow name, or timer.
- When the orchestrator allocates a sequence ID that history already holds, the kind must match:
  - activity versus child workflow versus timer;
  - for activities and child workflows, the name too.
- On a mismatch the executor throws `Dapr\Workflow\Runtime\NonDeterministicWorkflowException`, naming the ID, the
  expected kind and the actual kind. The worker then fails the orchestration, as it does for any executor exception.
- Timers of every origin are one kind: user timer, event timeout and retry.
- A history event that is never allocated is not checked (exclusion).

### B9. Determinism rules

These rules are normative. The readme's Workflows section and the `WorkflowContext` docblock restate them.

1. Sequence IDs come only from orchestrator calls (`callActivity`, `callChildWorkflow`, `createTimer`,
   `waitForExternalEvent` with a timeout, completion) and from retry-chain transitions. A retry consumes one ID for the
   timer and one for the next attempt. `whenAll` and `whenAny` consume none.
2. Retry-chain transitions and composite resolutions are processed in ascending history position within the yielded
   tree (B4). They never depend on array position, iteration of unordered data, wall-clock time or randomness. Event
   claiming in depth-first child order is the one exception, and it is deterministic too.
3. All time inputs come from history: retry start time, decision time, `fireAt` and the post-resolution clock.
   Durations are integer milliseconds.
4. Task execution IDs and child instance IDs are derived from history or from replay-stable inputs only.
5. `handle` predicates and orchestrator code must be pure functions of their inputs and of history-derived values.
6. History only grows. Events in a new turn sit after every earlier position. So under rules 1 to 3, IDs allocated in
   earlier turns are allocated identically on every later replay. The replay tests (completion criteria) prove this
   property.

### B10. Docs and examples

- `readme.md` gains a `# Workflows` section, which it has none of today. It covers:
  - registering and starting a worker, with a pointer to `examples/workflow-worker`;
  - the determinism rules in short form;
  - `whenAll` and `whenAny`;
  - retry policies;
  - `TaskFailedException` and `NonRetriableException`;
  - `getTaskExecutionId()` as an idempotency key.

  The existing "Deterministic workflow ID migration" subsection moves under it or links to it.
- `# Upgrading` → `## Changed behaviour` gains a workflow entry listing:
  - `Task` return types (B2);
  - memoised re-yield (B2);
  - `TaskFailedException` (B1, compatible);
  - replay mismatch detection now failing orchestrations whose code changed incompatibly while in flight (B8).
- `examples/workflow-worker`:
  - `worker.php` gains a fan-out/fan-in workflow and a retry workflow;
  - `README.md` documents both and replaces the stale `RetryWorkflow` section.

  `start-workflow.php` can start them.

## Exclusions

- **Full non-determinism detection.** B8 covers only kind and name mismatch at an allocated ID. It does not cover
  history events that are never allocated, or mismatched inputs.
- **Retry policies on timers, external events or composites.**
- **Cancellation** of losers or pending siblings. The protocol has no cancel action for activities. Losers are left
  running.
- **Go-style `Select`** (returns an index), and a `Task::then()`/promise API.
- **Activity attempt numbers, activity name in the history API, propagated history, trace context, cross-app routing**
  (`router`, `targetAppID`), and `historyPropagationScope`.
- **Python's `non_retryable_error_types` list.** `handle` covers it: `fn ($e) => !in_array($e->errorType, [...])`.
- **Changing the existing ID schemes** for timers, events and `getRandomId()`. The generated ID of a child workflow,
  with or without a retry policy, is the one scheme that changes (B7, listed under Upgrading).
- **The stale `ApprovalWorkflow`** section of the example README, unless a ticket touches it anyway.

## Constraints

- PHP 8.5, `declare(strict_types=1)`, the repo's mago lint and analyze configuration, and the code style in
  `AGENTS.md`.
- `grpc/grpc` and `google/protobuf` stay optional. The executor and every new runtime class must work without
  ext-grpc, because unit tests drive the executor with history arrays. Worker mapping is unit-tested with Proto
  messages (pure-PHP protobuf) through `tests/Mocks/TestableTaskHubGrpcWorker`. A protected seam for capturing the
  outgoing `WorkflowResponse` and `ActivityResponse` is acceptable.
- No breaking change to existing orchestrators. An orchestrator that uses none of the new APIs must:
  - emit exactly the same actions on the same history (same IDs, types, names, inputs, `fireAt`), except for the
    generated instance ID of a child workflow call that history has not recorded yet (B7);
  - see the same results.

  The only addition on the wire is `taskExecutionId` on `ScheduleTaskAction`. The generated child instance ID is the
  one changed value (it includes the execution ID, and recorded children keep their ID). Any further break needs a
  line in Upgrading and a rationale in the ticket.
- Proto sources stay at `DAPR_PROTO_COMMIT 09606654…` (`generate-grpc.sh`). Every field used here already exists in the
  generated classes: `TimerOriginActivityRetry`, `TimerOriginChildWorkflowRetry`, `RetryParentInstanceInfo`,
  `taskExecutionId` and `isNonRetriable`.
- Real sidecar behaviour is proven only by `tests/integration` in CI (`.github/workflows/integration.yml`).

## Completion criteria

1. Unit suite green: `vendor/bin/phpunit -c phpunit.xml --no-coverage`. The 705 existing tests pass unchanged, except
   assertions on the exception class, which may tighten from `\RuntimeException` to `TaskFailedException`.
   `composer lint` and `composer analyze` report no new findings.
2. **Replay harness.** A test helper drives the executor turn by turn like a sidecar:
   - it converts emitted actions into `taskScheduled`, `timerCreated` and `childWorkflowInstanceCreated` events;
   - it appends scripted completions, failures, timer fires and raised events with explicit `workflowStarted`
     timestamps.

   **Turn and prefix definitions.** Turn *k* runs the executor with `pastEvents` = the history after turn *k*−1 and
   `newEvents` = a `workflowStarted` event plus the scripted events *E<sub>k</sub>* (for turn 1, also
   `executionStarted`). It emits the actions *A<sub>k</sub>*. The harness then appends *E<sub>k</sub>* to the
   history, followed by the scheduled events *S<sub>k</sub>* that the sidecar records for the actions in
   *A<sub>k</sub>* (`taskScheduled`, `timerCreated`, `childWorkflowInstanceCreated`). A terminal
   `completeOrchestration` action has no scheduled event, so *S<sub>k</sub>* never contains one. Two prefixes of the
   accumulated history matter for each turn:
   - the **input prefix** *I<sub>k</sub>* = history after turn *k*−1 + *E<sub>k</sub>*. It holds every scheduled
     event of earlier turns and none of *S<sub>k</sub>*;
   - the **history prefix** *H<sub>k</sub>* = *I<sub>k</sub>* + *S<sub>k</sub>*. It is the history the sidecar holds
     when turn *k*+1 starts.

   For every scenario below, at every turn *k*, the harness executes the prefix as `pastEvents` with no new events
   and requires:
   - **History prefix.** Executing *H<sub>k</sub>* emits no actions except the terminal `completeOrchestration` of
     *A<sub>k</sub>*, if there is one. Every action it would otherwise emit is already recorded in *S<sub>k</sub>*
     or an earlier turn.
   - **Input prefix.** Executing *I<sub>k</sub>* emits exactly *A<sub>k</sub>*: the same IDs, kinds, payloads and
     `fireAt`, and the terminal action when there is one.
   - Both executions raise no `NonDeterministicWorkflowException`.
   - The history-prefix execution produces the same orchestrator-visible values as turn *k* (results, exceptions,
     `getCurrentDateTime()`). `isReplaying()` is excluded, because it legitimately differs.

   The input prefix deliberately excludes events from later turns. A later event can change what the orchestrator
   allocates (for example, an external event that has already arrived), so a replay with future events is not
   comparable to turn *k*.
3. Scenarios covered by 2:
   - fan-out of N activities with completions in reverse order;
   - whenAll fail-fast with a sibling pending, and with a later sibling completion arriving afterwards;
   - whenAny over activity, timer and event, with each kind winning;
   - whenAny loser yielded later;
   - nested composites;
   - two waits for one event name in one composite;
   - an activity retry that succeeds on attempt 3;
   - an activity retry that exhausts `maxAttempts`;
   - give-up by `handle`, by `isNonRetriable` and by `retryTimeout` (decision time just inside and just outside);
   - the delay cap;
   - retrying activities inside whenAll, with failures interleaved across children in both orders (the case that
     breaks child-order resolution);
   - a retrying child workflow with derived IDs and `retryParentInstanceInfo`;
   - histories cut mid-retry: after the failure, after `timerCreated`, after `timerFired`, and after the next
     `taskScheduled`.
4. B8 tests: a timer recorded where the code now schedules an activity, and an activity name change. Each fails with
   `NonDeterministicWorkflowException`.
5. Worker mapping tests:
   - failure details incl. `isNonRetriable` and `innerFailure`;
   - `taskExecutionId` on `ScheduleTaskAction` and from `ActivityRequest` into `ActivityContext`;
   - retry timer `name` and origin;
   - `retryParentInstanceInfo`;
   - `NonRetriableException` sets `isNonRetriable`.
6. CI integration tests (new cases in `tests/integration/WorkflowIntegrationTest.php` and `workflow-worker.php`) pass
   against daprd:
   - fan-out/fan-in result order;
   - whenAny event-vs-timer;
   - an activity that fails twice and then succeeds, with the same task execution ID seen on every attempt;
   - an exhausted retry surfacing `TaskFailedException`;
   - a child workflow retried once.
7. Docs and examples per B10.

## Verification split

- **Unit tests here prove:**
  - executor semantics and replay determinism (criteria 2 to 4);
  - `RetryPolicy` validation and delay arithmetic;
  - worker proto mapping in both directions (criterion 5).
- **Only CI can prove:**
  - that daprd accepts the timer origins, `taskExecutionId` and `retryParentInstanceInfo`;
  - that it records them in history and delivers them back (`ActivityRequest.taskExecutionId`, failure details with
    `isNonRetriable`);
  - that retry timers really fire;
  - that daprd accepts a fresh child instance per attempt;
  - that real event ordering matches the scripted histories.

## Decisions (2026-11-11)

1. An explicit child instance ID is reused on every retry attempt, matching Go. CI covers only generated IDs.
2. Replay mismatch detection ships, failing the orchestration with `NonDeterministicWorkflowException`.
3. `RetryPolicy` durations are `int|float|DateInterval`, with numbers in seconds.
4. `whenAny([])` throws.

## Decisions and rationale

- **Lazy, history-ordered resolution.** The PHP executor folds all history in first and then resolves yielded tasks.
  Resolving a composite's children in array order would allocate retry IDs in a different order once a new failure
  arrives for an earlier child. Example: in turn 1 child B fails and gets timer 5, and in turn 2 child A fails; A
  would then take ID 5 on replay. Processing transitions in history position (B4) reproduces the allocation order of
  durabletask-python's event-driven model. Advancing only awaited chains matches durabletask-go's poll-driven
  `internalScheduleTaskWithRetries`.
- **whenAny returns the `Task`.** This follows durabletask-python and .NET, and lets callers compare identity with
  `===`. Keys are preserved in whenAll because ordered string-keyed arrays are idiomatic in PHP.
- **Fail-fast whenAll with ignored late completions.** durabletask-python fails fast, but a late sibling completion
  then raises `ValueError` in `on_child_completed`. Its `WhenAllTask.__init__` also resets `_completed_tasks`, which
  loses children that were already complete. Both were found by a source probe and are deliberately not copied.
- **Honour `isNonRetriable`.** The flag is in the protocol and recorded in history, so it is deterministic, and
  Microsoft durabletask-go uses it. Dapr Go ignores it, and Python matches a magic type name.
- **Task execution ID is deterministic and preferred from history.** durabletask-go uses `uuid.NewString()` and
  relies on history for replay. PHP has no per-call state across turns, so the ID must be re-derivable. Execution ID
  input keeps continue-as-new generations distinct.
- **Early-event decision by history order, not by delivery turn (2026-11-11, at the ticket 02 review).** A first
  rule compared the turn that delivered the event with the turn that resumed the orchestrator, counting
  `workflowStarted` markers. It failed on history without markers: every event landed in turn 0, so a wait that had
  kept its timer was judged early on replay. Sources, at `dapr/durabletask-go` v0.15.1 (the version dapr/dapr
  v1.19.1 pins) and the vendored v0.16.0: `backend/orchestration.go` `applyWorkItem` adds a `WorkflowStarted` event
  to `NewEvents` before the inbox events on every turn, and dapr/dapr
  `pkg/runtime/wfengine/state/state.go` `ApplyRuntimeStateChanges` appends `NewEvents` to the stored history with no
  type filter. So the sidecar normally sends one marker per delivery. It is not guaranteed on every path: a stalled
  turn drops its marker, rerun-created histories append inbox items without one, and workers that advertise stateful
  history receive `pastEvents` as a suffix. This SDK advertises only `HEALTH_PING`. The rule must not depend on
  markers, so B4 compares positions. The order of events in history is the persisted information that normal turns,
  version stalls, suspend/resume and continue-as-new keep. Rerun-rebuilt histories do not keep it (see the scope note
  under B4), and the rule has no fallback for them.
- **Replay mismatch detection is in scope.** Without it, the replay tests required here cannot fail on the most likely
  bug, an ID allocated to the wrong kind, because the executor suppresses the action silently.

## Tickets

Run them in this order: [01](tickets/01-replay-harness-and-mismatch-detection.md) →
[02](tickets/02-typed-failures-and-fan-out.md) → [03](tickets/03-activity-task-execution-id.md) →
[04](tickets/04-activity-retry-policy.md) → [05](tickets/05-child-workflow-retry-policy.md).

## Sources

Read at pinned tags. Excerpts were collected on 2026-11-11.

- dapr/durabletask-go `v0.16.0` (`ed9a1b95`):
  - `task/activity.go` (`RetryPolicy`, `Validate`, `ActivityContext` with `GetTaskExecutionID`);
  - `task/orchestrator.go` (`internalScheduleTaskWithRetries`, `computeNextDelay`, `createTimerInternal`, child retry
    with `RetryParentInstanceInfo` and `TimerOriginChildWorkflowRetry`, `getNextSequenceNumber`, `onTaskFailed`,
    `onTimerFired`, `Select`);
  - `task/task.go` (`completionError`);
  - `task/executor.go`.

  `computeNextDelay` is identical at `v0.15.1`, the version pinned by dapr/go-sdk.
- dapr/go-sdk `v1.16.0` (`c90047cb`): has no `workflow/` package and re-exports
  `github.com/dapr/durabletask-go/workflow` (`examples/workflow/main.go`, `go.mod`). `examples/workflow-taskexecutionid`
  relies on the stable task execution ID.
- dapr/durabletask-python `v0.17.4` (`cb97b43b`):
  - `durabletask/task.py` (`RetryPolicy`, `RetryableTask.compute_next_delay`, `CompositeTask`, `WhenAllTask`,
    `WhenAnyTask`, `when_all`, `when_any`, `is_error_non_retryable`, `ActivityContext`);
  - `durabletask/worker.py` (`next_sequence_number`, `call_activity_function_helper`, `create_timer_internal`, the
    `taskFailed` and `timerFired` handling, `resume`);
  - `durabletask/deterministic.py`.
- dapr/python-sdk `workflow-v1.17.5` (`77970221`): `ext/dapr-ext-workflow/dapr/ext/workflow/retry_policy.py`,
  `dapr_workflow_context.py` (`when_all`, `when_any`), `workflow_activity_context.py`.
- dapr/durabletask-protobuf `v0.6.0` (`89e5df3f`) and the vendored copy at `09606654` in `proto/dapr/`:
  - `TaskScheduledEvent`, `TaskCompletedEvent` and `TaskFailedEvent` (`taskScheduledId`, `taskExecutionId`);
  - `TimerCreatedEvent` and `TimerFiredEvent` (`timerId`);
  - `TaskFailureDetails` (`isNonRetriable`, `innerFailure`);
  - `ScheduleTaskAction.taskExecutionId`;
  - `CreateTimerAction.origin` (`activityRetry`, `childWorkflowRetry`);
  - `CreateChildWorkflowAction.retryParentInstanceInfo`;
  - `ChildWorkflowInstanceFailedEvent`;
  - `ActivityRequest.taskExecutionId`.
- Contrast only: microsoft/durabletask-go `v1.0.0-beta3` (`c713409e`, `computeNextDelay` checks `NonRetriable()`) and
  microsoft/durabletask-python `v1.13.1` (`06bb2774`).
- Local: `src/Workflow/Runtime/*` and `tests/OrchestrationExecutorTest.php` at `b294b8a`.
