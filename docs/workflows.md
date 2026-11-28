# Workflows

Workflows are generator functions that the sidecar's durable task engine runs. Activities do the work with side
effects. Workflows and activities run in a worker process that needs `ext-grpc`, `grpc/grpc` and
`google/protobuf` (see the requirements at the top).

```php
$runtime = new \Dapr\Workflow\Runtime\WorkflowRuntime(); // DAPR_GRPC_ENDPOINT, or localhost:$DAPR_GRPC_PORT (50001)

$runtime->registerWorkflow('Checkout', static function (WorkflowContext $ctx, array $order): \Generator {
    $payment = yield $ctx->callActivity('Charge', $order);

    return ['paid' => $payment];
});
$runtime->registerActivity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1');

$runtime->start(); // blocks and serves work items until stop() or a fatal connection error
```

A runtime serves once: `stop()` asks it to finish the work item in progress, and after `start()` returns you create a
new `WorkflowRuntime` to serve again. While idle, PHP can observe a pending stop when the blocking gRPC read returns.
Dapr 1.19 sends idle health pings every 30 seconds by default. Allow for that interval when configuring the
worker process shutdown grace period.

`examples/workflow-worker` is a complete worker with a Docker setup and a script that starts workflows.

### Recovering from sidecar outages

During a transient sidecar outage, the worker retries the connection with backoff inside the same process.
On the fifth consecutive failure, `start()` throws the last error. A clean stream end resets the failure count.
A connection that lasts at least 60 seconds before failing starts a new failure streak.

For unattended recovery after the retry limit is reached, let the error end the worker process and configure
an external process supervisor to restart it on failure. Allow enough restart attempts for the sidecar to
recover during a prolonged outage.

### Token-protected sidecars

When the sidecar requires an API token (`DAPR_API_TOKEN` set on `daprd`), set the same `DAPR_API_TOKEN` for the
worker process. The default runtime sends it as `dapr-api-token` on every worker call; without it nothing changes, so
unprotected sidecars keep working. A worker you construct yourself and pass as `worker:` gets the token through its
constructor: `new TaskHubGrpcWorker(..., apiToken: $token)`.

A missing or wrong token ends `start()` at once with a `Dapr\Exceptions\GrpcException` that carries the sidecar's
status (`grpcStatus`, `details` and trailer `metadata`). Dapr 1.19 answers both with 16 (UNAUTHENTICATED) and
`Unauthorized`. UNAUTHENTICATED and PERMISSION_DENIED (7) bypass the retry loop. Correct the worker's credentials
before restarting it.

## Managing workflows

Any process can start and manage instances through the client, without gRPC:

```php
$id = $client->workflow->scheduleNewWorkflow('Checkout', input: ['item' => 'book']);
$state = $client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 120);   // throws WaitTimedOut

match ($state->runtimeStatus) {
    \Dapr\Workflow\WorkflowStatus::COMPLETED => $receipt = $state->getOutput(),
    \Dapr\Workflow\WorkflowStatus::FAILED => throw new RuntimeException($state->getFailureMessage() ?? 'failed'),
    default => null,
};

$client->workflow->raiseEvent($id, 'approved', ['by' => 'ada']);
$client->workflow->suspendWorkflow($id);   // also resumeWorkflow, terminateWorkflow, purgeWorkflow
```

`getWorkflowState()` reports `WorkflowStatus::STALLED` when an instance needs a workflow version the app
does not provide. A stalled instance is nonterminal. An unrecognized runtime status raises a
`Dapr\Exceptions\DaprException` that names the status.

### History, listing and rerun

These operations use the optional gRPC workflow client. Install `ext-grpc`, `grpc/grpc` and `google/protobuf`;
the existing HTTP lifecycle handler above remains available. The connection reads `DAPR_GRPC_ENDPOINT` or
`DAPR_GRPC_PORT`, TLS and `DAPR_API_TOKEN` through the shared sidecar configuration.

```php
$management = \Dapr\Workflow\WorkflowClient::fromEnvironment(timeout: 30.0);
$history = $management->getWorkflowHistory($id);
foreach ($history->events as $event) {
    echo $event->eventId, ' ', $event->type, PHP_EOL;
    // $event->timestamp and $event->data contain the time and event-specific fields.
}

$page = $management->listWorkflowInstances(pageSize: 50, instanceIdPrefix: 'order-');
foreach ($page->instanceIds as $instanceId) {
    // Fetch each instance's state separately if needed.
}
if ($page->continuationToken !== null) {
    $next = $management->listWorkflowInstances(
        pageSize: 50,
        continuationToken: $page->continuationToken,
        instanceIdPrefix: 'order-',
    );
}
```

Listing returns IDs and an opaque continuation token; the Dapr 1.19 RPC supports a prefix filter, not status or date
filters. History preserves event order and the sidecar's event IDs. Event-specific data follows protobuf JSON
encoding, so embedded bytes are base64 strings and 64-bit integer fields can be strings.

Rerun forks persisted history at an activity or child-workflow event ID. Use an actual `eventId` from the history,
not the event's offset in the array. Supply a new instance ID to identify the fork; the result returns the identity
the sidecar actually selected and whether the rerun is staged. Existing history is retained.

```php
$fork = $management->rerunWorkflow(
    instanceId: $id,
    eventId: $activityEventId,
    newInstanceId: 'order-repaired-123',
    input: ['amount' => 100],
    overwriteInput: true,
);
echo $fork->newInstanceId;
```

Input replacement applies only with `overwriteInput: true`; `input: null` then explicitly replaces the selected
operation's input with JSON null. Reruns are never automatically retried. Each operation has a typed `...Async`
counterpart and uses the shared gRPC error contract. Read the timed external-event limitation below before rerunning
such a workflow.

## Determinism rules

The engine re-runs your workflow function from the start on every turn and resolves each yielded task from recorded
history. Workflow code must therefore make the same calls in the same order every time:

1. Sequence IDs come only from orchestrator calls: `callActivity`, `callChildWorkflow`, `createTimer`,
   `waitForExternalEvent` with a timeout, and completion, and from the retries of a call that has a
   [retry policy](#retry-policies) (a retry takes one ID for its timer and one for the next attempt). `whenAll` and
   `whenAny` take none.
2. Do not read the clock, random numbers, the environment, files or the network in workflow code. Use
   `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and do the rest in activities.
3. Whatever decides which calls you make must be a pure function of the workflow input and of task results. That
   includes the `handle` predicate of a retry policy, which runs again on every replay.
4. Do not change the order, kind or name of calls in code that has in-flight instances. A mismatch with the recorded
   history fails the orchestration with `NonDeterministicWorkflowException` instead of resuming with wrong results.
   Finish or terminate such instances first, or version the workflow.

See also [Deterministic workflow ID migration](#replay-stable-random-ids).

## Fan-out and fan-in

`callActivity()`, `callChildWorkflow()`, `createTimer()` and `waitForExternalEvent()` return a `Task`. `createTimer()`
takes seconds (`1.5`), a `DateInterval`, or the time to fire at, computed from `$ctx->getCurrentDateTime()`. Calling them
schedules the work; yielding the task waits for it. Create several tasks first to run them in parallel, then wait with
`whenAll` or `whenAny`:

```php
$tasks = [];
foreach ($input['orders'] as $id => $order) {
    $tasks[$id] = $ctx->callActivity('Ship', $order);
}
$receipts = yield $ctx->whenAll($tasks);   // ['A-1' => ..., 'B-7' => ...]

$approval = $ctx->waitForExternalEvent('approved');
$deadline = $ctx->createTimer(3600);
$winner = yield $ctx->whenAny([$approval, $deadline]);
if ($winner === $deadline) {
    // timed out
} else {
    $data = $winner->getResult();
}
```

- `whenAll` resolves to an array with the input's keys in the input's order, however the tasks finish. It fails fast:
  if tasks fail, the failure that comes first in history (not in array order) is rethrown unchanged. Tasks still
  pending are ignored. `whenAll([])` resolves to `[]`.
- `whenAny` resolves to the `Task` that finished first, successful or failed. It does not throw a failure; call
  `$winner->getResult()` to get the value or the exception. The other tasks stay pending, and you can yield them later.
  `whenAny([])` throws `InvalidArgumentException`.
- Elements must be `Task` objects, each at most once per array. Composites can be nested.
- A task remembers its outcome. Yielding a task again returns the same value or throws the same exception, and
  schedules or consumes nothing. `$task->getResult()` throws `LogicException` until the task has resolved.
- Two waits for the same event name in one composite receive the raised events in array order. A `whenAny` loser
  does not consume its event; a later wait gets it. Only the tasks inside the yielded composite are advanced.

## Failures

A failed activity or child workflow throws `Dapr\Workflow\Runtime\TaskFailedException` into the workflow. It extends
`\RuntimeException` and its message is `"<errorType>: <errorMessage>"`. It also exposes `taskName`, `taskKind`
(`activity` or `childWorkflow`), `errorType`, `errorMessage`, `stackTrace`, `isNonRetriable` and `innerFailure` (a
`FailureDetails` of the same shape, or null).

```php
try {
    yield $ctx->callActivity('Charge', $order);
} catch (TaskFailedException $e) {
    $declined = $e->errorType === CardDeclined::class;
}
```

`ExternalEventTimeoutException` (a timed `waitForExternalEvent`) is unchanged.

### Completion transport failures

Treat activity execution as at-least-once and make activity side effects idempotent. An activity can finish its
side effects before the worker can confirm completion with Dapr. A completion transport error causes the worker to
reconnect to the work-item stream.

The Dapr 1.19 integration suite contains four completion probes covering activity and orchestration tasks. Each
probe either skips the completion RPC or lets the real RPC return OK and then simulates a lost reply at the SDK
worker's completion hook. The final workflow output identifies which execution supplied the recorded result.
The CI log reports the final state, activity and orchestration body counts, elapsed time to the next attempt to open the stream,
and elapsed time to a second target execution when one occurs. A second workflow confirms the worker can receive
work after reconnecting. For the lost-reply cases, the worker stays active for five more seconds after that
workflow completes. The log includes the actual observation duration. The counts apply only through the end
of that window.

## Retry policies

Pass a `RetryPolicy` to `callActivity()` or `callChildWorkflow()` to retry a failed activity or child workflow on
durable timers. The examples use `callActivity()`; the [child workflows](#retrying-child-workflows) part below lists
what differs.

```php
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;

$policy = new RetryPolicy(
    maxAttempts: 5,
    firstRetryInterval: 1,          // seconds; int|float|DateInterval
    backoffCoefficient: 2.0,
    maxRetryInterval: 30,
    retryTimeout: 300,
    handle: static fn (TaskFailedException $e): bool => $e->errorType !== InvalidOrder::class,
);
$receipt = yield $ctx->callActivity('Charge', $order, retryPolicy: $policy);
```

- `maxAttempts` counts the first execution: 3 means at most three executions. `firstRetryInterval` is required. The
  other arguments are optional, and a `backoffCoefficient` below 1 or a non-positive duration throws
  `InvalidArgumentException`.
- Durations are seconds as `int` or `float`, or a `DateInterval` without years, months or `invert`. They are
  truncated to whole milliseconds.
- After attempt *n* fails, the delay is `min(firstRetryInterval × backoffCoefficient^(n−1), maxRetryInterval)`: 1, 2,
  4, 5, 5 seconds for a first interval of 1, a coefficient of 2 and a cap of 5. Without `maxRetryInterval` there is no
  cap. The timer fires at the orchestration time of the turn that delivered the failure, plus the delay.
- The call gives up, and the task fails with the last attempt's `TaskFailedException`, when any of these holds:
  - `n >= maxAttempts`;
  - the failure has `isNonRetriable = true` (see below);
  - `handle` returns `false`;
  - the retry timeout has expired: the orchestration time of the turn that delivered the failure is later than the
    orchestration time of the `callActivity()` call plus `retryTimeout`. This uses orchestration time, never the wall
    clock;
  - the retry timer would fire after `9999-12-31T23:59:59.999999999Z`, the last instant a protobuf Timestamp can
    hold. This only happens with an uncapped backoff that grows past the supported range, such as a coefficient of
    `1e100`; set `maxRetryInterval` to keep it from happening. The call gives up instead of clamping the timer.
- `handle` runs during replay, so it must be a pure function of the exception. An exception that it throws fails the
  orchestration.
- A retry takes two sequence IDs from the same counter as every other call: one for the timer and one for the next
  attempt. The timer is named `<activity>-retry`. Every attempt and the timer carry the call's
  [task execution ID](#task-execution-id).
- Only a task that is yielded, directly or inside `whenAll`/`whenAny`, advances. A retrying task that is never awaited
  makes no further attempts. Inside a composite, the retries of several tasks advance in history order.

An activity or child workflow stops its own retries by throwing `Dapr\Workflow\Runtime\NonRetriableException` (a
`\RuntimeException`, subclasses included). The worker then reports the failure with `isNonRetriable = true`, and no
policy retries it. The flag is part of the Dapr protocol and shows up on the `TaskFailedException` as
`$e->isNonRetriable`. A failure with the error type `NonDeterministicWorkflowException`, which a failing child workflow
reports, is never retried either. It signals a workflow code change that is incompatible with the history of running
instances, not a transient fault, so the call fails with it at once.

```php
$runtime->registerActivity('Charge', static function (ActivityContext $ctx, array $order): string {
    if ($order['amount'] <= 0) {
        throw new NonRetriableException('Nothing to charge.');   // runs once, whatever the policy says
    }

    return $payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
});
```

### Retrying child workflows

`callChildWorkflow($name, $input, retryPolicy: $policy)` applies the policy above to a child: the same attempts,
delays, `handle` predicate, retry timeout and give-up rules, and a final `TaskFailedException` with `taskKind`
`childWorkflow`. The differences:

- **Every attempt is a new child instance.** Without an explicit `$instanceId`, each attempt gets an ID derived from the
  parent's instance ID, its execution ID and that attempt's own sequence ID, so the IDs are distinct, stable across
  replays and different in every continue-as-new generation. If the sidecar sends no execution ID (Dapr v1.19.1 sends
  one whenever the request carries the `executionStarted` event), the ID is derived from the instance ID and the
  sequence ID alone, and generations are not told apart. An
  explicit `$instanceId` is reused by every attempt, as in the Go SDK. Dapr must then accept starting an instance under
  the ID of an earlier failed attempt. Pass no ID if you want a fresh instance per attempt.
- **Attempts 2 and later link back to the first attempt.** They carry `retryParentInstanceInfo` with the first
  attempt's instance ID, which Dapr records on the child's creation event. The first attempt carries none.
- **The retry timer is named `<workflow>-retry`** and has the origin `childWorkflowRetry` with the first attempt's
  instance ID. There is no task execution ID for a child.
- **`NonRetriableException` in the child stops the retries.** A child orchestrator that throws it (or a subclass)
  fails with `isNonRetriable = true`, which the parent's policy honours.

```php
$result = yield $ctx->callChildWorkflow('Fulfil', $order, retryPolicy: new RetryPolicy(3, firstRetryInterval: 5));
```

## Task execution ID

Every `callActivity()` call has a task execution ID, a UUID-formatted string that the activity reads with
`$ctx->getTaskExecutionId()`. Use it as the idempotency key for side effects that must not happen twice, such as a
payment request or an email. The sidecar redelivers an activity after a worker crash, and a retried call runs the
activity again. All of these runs of one call see the same ID, while `getTaskId()` differs per attempt.

```php
$runtime->registerActivity('Charge', static function (ActivityContext $ctx, array $order): string {
    return $payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
});
```

- The ID belongs to the call, not to the attempt: all attempts of one call share it.
- It is derived from the instance ID, the execution ID and the call's sequence ID, so a replay computes the same
  value. A continue-as-new generation has a new execution ID and therefore different IDs, even though its sequence IDs
  start over. When history already holds an ID for the call, that value wins. If the sidecar sends no execution ID,
  the ID is derived from the instance ID and the sequence ID alone, so continue-as-new generations are no longer told
  apart. Dapr v1.19.1 sends one whenever the request carries the `executionStarted` event.
- It is not random and is not a secret. Do not parse it.
- `getTaskExecutionId()` returns `''` when the sidecar sends no ID.

## Replay-stable random IDs

`WorkflowContext::getRandomId($purpose)` returns an ID derived from the instance ID, the purpose and how many times
the workflow has asked for one, so every call gives a new ID and a replay gives the same IDs again:

```php
$orderId = $context->getRandomId('order');
$invoiceId = $context->getRandomId('invoice');
```

Version 1 (`getRandomId('order', version: 1)`) derives the ID from the next task position instead, so calls without a
task scheduled in between return the same ID. Do not change the version while an execution is in flight.

## Known limitations

- Rerunning a workflow with the workflow rerun API is unreliable for workflows that use timed external-event waits
  (`waitForExternalEvent` with a timeout). Dapr v1.19.1 rebuilds the history of a rerun with the scheduling events
  after the copied raised events, so an event can appear before the timer that originally preceded it. The rerun may
  then fail with `NonDeterministicWorkflowException` or take a different event-versus-timeout decision. The SDK does
  not try to work around this.
- After continue-as-new, events carried over to the new generation keep their order per event name. The order across
  different event names may differ from the order in which the previous generation received them.
