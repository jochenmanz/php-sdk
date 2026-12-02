# Workflows

Workflows are generator functions driven by the sidecar's durable task engine; activities perform the work with side
effects. Workflows and activities run in a worker process that requires the optional gRPC dependencies (`ext-grpc`,
`grpc/grpc` and `google/protobuf`; see [gRPC client](client.md#grpc-client)).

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
new `WorkflowRuntime` to serve again. While idle, PHP observes a pending stop when the blocking gRPC read returns.
Dapr 1.19 sends idle health pings every 30 seconds by default—allow for that interval in your worker shutdown grace
period.

[`examples/workflow-worker`](../examples/workflow-worker/README.md) is a complete worker with a Docker Compose setup
and starter scripts.

### Recovering from sidecar outages

During a transient sidecar outage, the worker retries the connection with backoff inside the same process. On the fifth
consecutive failure, `start()` throws the last error. A clean stream end resets the failure count, and a connection
lasting at least 60 seconds before failing starts a new streak.

For unattended recovery after the retry limit is reached, let the error terminate the worker and have your process
supervisor restart it with enough restart attempts for the sidecar to recover.

### Token-protected sidecars

When the sidecar requires an API token (`DAPR_API_TOKEN` set on `daprd`), set the same `DAPR_API_TOKEN` for the worker
process. The default runtime sends it as `dapr-api-token` on every worker call. A custom worker passed as `worker:`
takes the token via its constructor: `new TaskHubGrpcWorker(..., apiToken: $token)`.

A missing or wrong token ends `start()` immediately with a `Dapr\Exceptions\GrpcException` carrying `grpcStatus`,
`details` and trailer `metadata`. `UNAUTHENTICATED` (16) and `PERMISSION_DENIED` (7) bypass the retry loop so invalid
credentials fail fast.

## Managing workflows

Any process can start and manage instances over HTTP through `$client->workflow`, without gRPC:

```php
$id = $client->workflow->scheduleNewWorkflow('Checkout', input: ['item' => 'book']);
$state = $client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 120); // throws WaitTimedOut

match ($state->runtimeStatus) {
    \Dapr\Workflow\WorkflowStatus::COMPLETED => $receipt = $state->getOutput(),
    \Dapr\Workflow\WorkflowStatus::FAILED => throw new RuntimeException($state->getFailureMessage() ?? 'failed'),
    default => null,
};

$client->workflow->raiseEvent($id, 'approved', ['by' => 'ada']);
$client->workflow->suspendWorkflow($id); // also resumeWorkflow, terminateWorkflow, purgeWorkflow
```

`getWorkflowState()` reports `WorkflowStatus::STALLED` (nonterminal) when an instance requires a workflow version the
app does not provide. An unrecognized runtime status throws a `Dapr\Exceptions\DaprException` naming the status.

### History, listing and rerun

History, paginated listing and rerun use the optional gRPC `WorkflowClient` (`ext-grpc`, `grpc/grpc`,
`google/protobuf`), sharing `DAPR_GRPC_ENDPOINT`, `DAPR_GRPC_PORT`, TLS and `DAPR_API_TOKEN` through `SidecarConfig`:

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

Listing returns IDs and an opaque continuation token; the Dapr 1.19 RPC supports a prefix filter only (not status or
date filters). History preserves event order and sidecar event IDs; event-specific data follows protobuf JSON encoding
(embedded bytes are base64 strings, 64-bit integers may be strings).

Rerun forks persisted history at an activity or child-workflow `eventId` (the sidecar's event ID, not the array
offset). Supply a new instance ID to identify the fork; existing history is kept.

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

Input replacement applies only with `overwriteInput: true` (`input: null` then explicitly replaces the input with JSON
`null`). Reruns are never automatically retried. Each operation has a typed `...Async` counterpart and uses the shared
`GrpcException` error contract. See [Known limitations](#known-limitations) before rerunning workflows with timed
external-event waits.

## Determinism rules

The engine replays your workflow function from the start on every turn, resolving yielded tasks from recorded history.
Workflow code must make the same calls in the same order on every replay:

1. Sequence IDs come only from orchestrator calls: `callActivity`, `callChildWorkflow`, `createTimer`,
   `waitForExternalEvent` with a timeout, completion, and retries of a call with a [retry policy](#retry-policies)
   (each retry takes one ID for its timer and one for the next attempt). `whenAll` and `whenAny` take none.
2. Never read the wall clock, random numbers, environment variables, files or network directly in workflow code. Use
   `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and put side effects in activities.
3. Decisions affecting which calls are made—including a retry policy's `handle` predicate—must be pure functions of
   workflow input and task results.
4. Do not change the order, kind or name of calls while instances are in flight; a mismatch fails the orchestration
   with `NonDeterministicWorkflowException`. Finish or terminate in-flight instances first, or version the workflow.

See also [Replay-stable random IDs](#replay-stable-random-ids).

## Fan-out and fan-in

`callActivity()`, `callChildWorkflow()`, `createTimer()` and `waitForExternalEvent()` return a `Task`. `createTimer()`
accepts seconds (`1.5`), a `DateInterval`, or a target timestamp derived from `$ctx->getCurrentDateTime()`. Calling
them schedules the work; yielding waits for completion. Schedule several tasks first and await them with `whenAll` or
`whenAny`:

```php
$tasks = [];
foreach ($input['orders'] as $id => $order) {
    $tasks[$id] = $ctx->callActivity('Ship', $order);
}
$receipts = yield $ctx->whenAll($tasks); // ['A-1' => ..., 'B-7' => ...]

$approval = $ctx->waitForExternalEvent('approved');
$deadline = $ctx->createTimer(3600);
$winner = yield $ctx->whenAny([$approval, $deadline]);
if ($winner === $deadline) {
    // timed out
} else {
    $data = $winner->getResult();
}
```

- `whenAll` returns an array preserving input keys and order. It fails fast with the failure that came first in history
  (not array order), leaving pending tasks ignored. `whenAll([])` resolves to `[]`.
- `whenAny` resolves to the first `Task` to finish (whether succeeded or failed) without throwing; call
  `$winner->getResult()` to read its value or rethrow its failure. Losing tasks stay pending and may be yielded later.
  `whenAny([])` throws `InvalidArgumentException`.
- Composite elements must be unique `Task` instances; composites may be nested.
- A resolved task remembers its outcome: yielding it again replays the same value or exception without scheduling new
  work. Calling `$task->getResult()` before resolution throws `LogicException`.
- Two waits for the same event name in one composite receive raised events in array order. A `whenAny` loser does not
  consume its event; a later wait receives it.

## Failures

A failed activity or child workflow throws `Dapr\Workflow\Runtime\TaskFailedException` into the workflow (extends
`\RuntimeException` and implements `DaprThrowable`). Its message is `"<errorType>: <errorMessage>"` and it exposes
`taskName`, `taskKind` (`activity` or `childWorkflow`), `errorType`, `errorMessage`, `stackTrace`, `isNonRetriable` and
`innerFailure` (`?FailureDetails`).

```php
try {
    yield $ctx->callActivity('Charge', $order);
} catch (TaskFailedException $e) {
    $declined = $e->errorType === CardDeclined::class;
}
```

A timed `waitForExternalEvent()` that expires throws `ExternalEventTimeoutException`.

### At-least-once execution and completion failures

Treat activity execution as at-least-once and make side effects idempotent (see [Task execution ID](#task-execution-id)).
An activity can finish its side effects before the worker confirms completion with Dapr; a completion transport error
causes the worker to reconnect to the work-item stream, and the sidecar may redeliver the task.

## Retry policies

Pass a `RetryPolicy` to `callActivity()` or `callChildWorkflow()` to retry failures on durable timers:

```php
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;

$policy = new RetryPolicy(
    maxAttempts: 5,
    firstRetryInterval: 1, // seconds; int|float|DateInterval
    backoffCoefficient: 2.0,
    maxRetryInterval: 30,
    retryTimeout: 300,
    handle: static fn(TaskFailedException $e): bool => $e->errorType !== InvalidOrder::class,
);
$receipt = yield $ctx->callActivity('Charge', $order, retryPolicy: $policy);
```

- `maxAttempts` includes the initial attempt (`3` = at most three executions). `firstRetryInterval` is required;
  `backoffCoefficient < 1` or non-positive durations throw `InvalidArgumentException`. Durations accept `int|float`
  seconds or a `DateInterval` without years, months or `invert`, truncated to whole milliseconds.
- After attempt *n* fails, the delay is `min(firstRetryInterval × backoffCoefficient^(n−1), maxRetryInterval)`, fired
  relative to the orchestration time of the turn that delivered the failure.
- Retries stop and the last `TaskFailedException` is thrown when any of these holds:
  - `n >= maxAttempts`;
  - `$e->isNonRetriable` is `true` (or `errorType` is `NonDeterministicWorkflowException`);
  - `handle` returns `false` (`handle` runs during replay and must be pure; exceptions from `handle` fail the
    orchestration);
  - orchestration time exceeds the initial call's orchestration time plus `retryTimeout`;
  - the next retry timer would overflow protobuf `Timestamp` (`9999-12-31T23:59:59.999999999Z`; set `maxRetryInterval`
    to prevent uncapped growth).
- Each retry consumes two sequence IDs (timer `<name>-retry` and next attempt) and advances only while the task is
  awaited (directly or inside `whenAll`/`whenAny`).

Throw `Dapr\Workflow\Runtime\NonRetriableException` (or a subclass) inside an activity or child workflow to mark the
failure `isNonRetriable = true` and bypass any retry policy:

```php
$runtime->registerActivity('Charge', static function (ActivityContext $ctx, array $order): string {
    if ($order['amount'] <= 0) {
        throw new NonRetriableException('Nothing to charge.'); // runs once, whatever the policy says
    }

    return $payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
});
```

### Retrying child workflows

`callChildWorkflow($name, $input, retryPolicy: $policy)` applies the same rules with a few differences:

- **Instance IDs:** Without an explicit `$instanceId`, each attempt gets a distinct replay-stable ID derived from the
  parent's instance ID, execution ID and that attempt's sequence ID (unique across continue-as-new generations whenever
  the sidecar supplies an execution ID, which Dapr v1.19.1 does on `executionStarted`). An explicit `$instanceId` is
  reused across attempts (requiring Dapr to accept reusing a failed instance ID); omit it for a fresh instance per
  attempt.
- **Retry linkage & timers:** Attempts 2+ carry `retryParentInstanceInfo` pointing to the first attempt's instance ID,
  and retry timers are named `<workflow>-retry` with origin `childWorkflowRetry`. Child workflows have no task
  execution ID.
- **`NonRetriableException`:** Throwing it in a child orchestrator sets `isNonRetriable = true` for the parent's policy.

```php
$result = yield $ctx->callChildWorkflow('Fulfil', $order, retryPolicy: new RetryPolicy(3, firstRetryInterval: 5));
```

## Task execution ID

Every `callActivity()` call gets a deterministic UUID-formatted execution ID available inside the activity via
`$ctx->getTaskExecutionId()`. Use it as an idempotency key for external side effects: every redelivery or retry of the
same call sees the same execution ID, whereas `getTaskId()` changes per attempt.

```php
$runtime->registerActivity('Charge', static function (ActivityContext $ctx, array $order): string {
    return $payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
});
```

- Derived from instance ID, execution ID and call sequence ID (so replays match, continue-as-new generations get fresh
  IDs, and any ID already recorded in history wins). If the sidecar sends no execution ID, derivation falls back to
  instance ID + sequence ID.
- Not random and not a secret—do not parse it. Returns `''` when the sidecar sends no ID.

## Replay-stable random IDs

`WorkflowContext::getRandomId($purpose)` returns a replay-stable ID derived from the instance ID, purpose, and call
count, so repeated calls produce distinct IDs that stay identical across replays:

```php
$orderId = $context->getRandomId('order');
$invoiceId = $context->getRandomId('invoice');
```

Version 1 (`getRandomId('order', version: 1)`) derives the ID from the next task position instead, so consecutive calls
with no task scheduled between them return the same ID. Do not change the version while instances are in flight.

## Known limitations

- **Rerunning workflows with timed external-event waits:** In Dapr v1.19.1, rerun rebuilds history with scheduling events
  after copied raised events, so an event can appear before the timer that originally preceded it, causing
  `NonDeterministicWorkflowException` or a flipped event-vs-timeout branch. The SDK does not work around this.
- **Continue-as-new event ordering:** Carried-over events keep their order per event name, but relative order across
  different event names may differ from the previous generation.
