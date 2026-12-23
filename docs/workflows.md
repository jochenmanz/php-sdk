# Workflows

A workflow is a function whose progress Dapr records: after a crash or a deployment it goes on where it was. Its steps,
the activities, do the actual work. You write both in PHP, a worker serves them, and any process can start and steer
instances through `$client->workflow`.

## Writing a workflow

A workflow is a generator. It asks its context for work and yields to wait for the result:

```php
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\WorkflowContext;

$registry = new Registry()
    ->workflow('Checkout', static function (WorkflowContext $ctx, array $order): \Generator {
        $receipt = yield $ctx->callActivity('Charge', $order);
        yield $ctx->createTimer(60); // seconds
        yield $ctx->callActivity('Ship', ['order' => $order, 'receipt' => $receipt]);

        return $receipt;
    })
    ->activity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1')
    ->activity('Ship', ShipOrder::class); // an invokable class
```

A class gets a new object for every activity and every turn of a workflow, or whatever object your container returns. Do not
keep state in it: the next turn may run in another process.

Inputs and results travel as JSON, so an array arrives as an array and an object as an array of its public properties.

## Running a worker

A worker is a long-running process next to the sidecar:

```php
use Dapr\Workflow\Runtime\WorkflowWorker;

WorkflowWorker::inProcess($registry)->run(); // until SIGTERM or SIGINT, or stop()
```

```bash
dapr run --app-id shop -- php worker.php
```

It finds the sidecar through `DAPR_GRPC_ENDPOINT`, or on localhost through `DAPR_GRPC_PORT` (default 50001), which
`dapr run` sets. This is the one part of the SDK that uses gRPC, because Dapr offers workflows to workers over nothing
else. It needs no PHP extension and no further package. `DAPR_API_TOKEN` is sent when it is set.

The worker opens a lost connection again. When five attempts in a row fail, or the sidecar refuses the token, `run()`
throws: let a process manager such as systemd, Supervisor or Kubernetes restart it. The state store of the sidecar needs
the metadata `actorStateStore: "true"`, as for actors.

### Where the work runs

| | `WorkflowWorker::inProcess($registry)` | `WorkflowWorker::dispatchingTo('http://127.0.0.1:8080')` |
| --- | --- | --- |
| Runs activities and workflow code in | the worker process | the web server of your app, one request per work item |
| In parallel | up to `concurrency` (default 1), but only while an activity waits for a call of this SDK | up to `concurrency` (default 8), each in a PHP worker of its own |
| New code is picked up | when the worker restarts | with the next request |
| Good for | light or few activities, a container of its own | activities that block or compute, and apps on php-fpm |

For dispatching, register the same workflows with the app:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()->workflows($registry)->build();
```

`DaprAppHandler` then serves `POST /dapr/workflow/work-item`. Set the same `APP_API_TOKEN` for the app, its worker and the
sidecar: the worker signs every work item with it, and the app refuses anything else. The token itself would not be
enough, because the sidecar also adds it to calls that other apps make through service invocation. To use a secret of its
own, pass `secret:` to `dispatchingTo()` and `workflows()`.

Keep `concurrency` below the number of PHP workers. A request may take an hour (`timeout:`), so also check the limits of
your web server. While the app cannot be reached, the worker keeps asking. An activity that crashes the app five times fails
with the error type `AppCrashed`.

### Symfony and Laravel

List invokable services or classes by name, in the `dapr` configuration of Symfony or in `config/dapr.php`:

```yaml
dapr:
  workflows: { Checkout: App\Workflow\Checkout }
  activities: { Charge: App\Workflow\Charge, Ship: App\Workflow\Ship }
```

Then start the worker. Without `--dispatch` it runs the work itself:

```bash
php artisan dapr:workflows --dispatch=http://127.0.0.1:8080 --concurrency=8   # Laravel
php bin/console dapr:workflows --dispatch=http://127.0.0.1:8080               # Symfony
```

## Managing instances

Starting, watching and steering instances goes over HTTP and needs no worker in the same process or language:

```php
$client = \Dapr\Client\DaprClient::create();
$id = $client->workflow->scheduleNewWorkflow('Checkout', input: ['item' => 'book']);
$state = $client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 120); // throws WaitTimedOut

match ($state->runtimeStatus) {
    \Dapr\Workflow\WorkflowStatus::COMPLETED => $receipt = $state->getOutput(),
    \Dapr\Workflow\WorkflowStatus::FAILED => throw new RuntimeException($state->getFailureMessage() ?? 'failed'),
    default => null,
};

```

The timeout bounds the polling: no pause between two status checks runs past it. A status request already in flight
when it passes is still awaited, within the client's own request timeout, and returned when it shows the instance
finished.

For running instances use `raiseEvent()`, `suspendWorkflow()`, `resumeWorkflow()` or `terminateWorkflow()`. Use `purgeWorkflow()` after completion.

`getWorkflowState()` reports `WorkflowStatus::STALLED` (nonterminal) when an instance requires a workflow version the
app does not provide. An unrecognized runtime status throws a `Dapr\Exceptions\DaprException` naming the status.

## Determinism rules

The engine replays your workflow function from the start on every turn, resolving yielded tasks from recorded history.
Workflow code must make the same calls in the same order on every replay:

1. Sequence IDs come only from workflow calls: `callActivity`, `callChildWorkflow`, `createTimer`,
   `waitForExternalEvent` with a timeout, completion, and retries of a call with a [retry policy](#retry-policies)
   (each retry takes one ID for its timer and one for the next attempt). `whenAll` and `whenAny` take none.
2. Never read the wall clock, random numbers, environment variables, files or network directly in workflow code. Use
   `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and put side effects in activities.
3. Decisions affecting which calls are made—including a retry policy's `handle` predicate—must be pure functions of
   workflow input and task results.
4. Do not change the order, kind or name of calls while instances are in flight; a mismatch fails the workflow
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

Event names match in any case. A timed `waitForExternalEvent()` that expires throws `ExternalEventTimeoutException`.

### At-least-once execution and completion failures

Treat activity execution as at-least-once and make side effects idempotent (see [Task execution ID](#task-execution-id)).
An activity can finish its side effects before the worker confirms completion with Dapr; a completion transport error
causes the worker to reconnect to the work-item stream, and the sidecar may redeliver the task.

Results can only be reported on the connection the work came from. When that connection closes, the worker therefore cancels
the work in progress: `TaskCancelled` is thrown at the next SDK call or `Concurrent::delay()`, so `finally` blocks run.
Code that never waits on the SDK runs to its end, and its result is discarded. The sidecar then hands the task out again.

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
    workflow);
  - orchestration time exceeds the initial call's orchestration time plus `retryTimeout`;
  - the next retry timer would overflow protobuf `Timestamp` (`9999-12-31T23:59:59.999999999Z`; set `maxRetryInterval`
    to prevent uncapped growth).
- Each retry consumes two sequence IDs (timer `<name>-retry` and next attempt) and advances only while the task is
  awaited (directly or inside `whenAll`/`whenAny`).

Throw `Dapr\Workflow\Runtime\NonRetriableException` (or a subclass) inside an activity or child workflow to mark the
failure `isNonRetriable = true` and bypass any retry policy:

```php
$registry->activity('Charge', static function (ActivityContext $ctx, array $order): string {
    if ($order['amount'] <= 0) {
        throw new NonRetriableException('Nothing to charge.'); // runs once, whatever the policy says
    }

    return $payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
});
```

### Retrying child workflows

`callChildWorkflow($name, $input, retryPolicy: $policy)` applies the same rules with a few differences:

- **Instance IDs:** Without an explicit `$instanceId`, each attempt gets a distinct replay-stable ID derived from the
  parent's instance ID, execution ID and that attempt's sequence ID (unique across continue-as-new generations). An explicit `$instanceId` is
  reused across attempts (requiring Dapr to accept reusing a failed instance ID); omit it for a fresh instance per
  attempt.
- **Retry linkage & timers:** Attempts 2+ carry `retryParentInstanceInfo` pointing to the first attempt's instance ID,
  and retry timers are named `<workflow>-retry` with origin `childWorkflowRetry`. Child workflows have no task
  execution ID.
- **`NonRetriableException`:** Throwing it in a child workflow sets `isNonRetriable = true` for the parent's policy.

```php
$result = yield $ctx->callChildWorkflow('Fulfil', $order, retryPolicy: new RetryPolicy(3, firstRetryInterval: 5));
```

## Task execution ID

Every `callActivity()` call gets a deterministic UUID-formatted execution ID available inside the activity via
`$ctx->getTaskExecutionId()`. Use it as an idempotency key for external side effects: every redelivery or retry of the
same call sees the same execution ID, whereas `getTaskId()` changes per attempt.

```php
$registry->activity('Charge', static function (ActivityContext $ctx, array $order): string {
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

## Limits

- **Size:** an input, a result or a history that is larger than the sidecar accepts (4 MiB by default,
  `--max-body-size`) cannot be delivered. An activity or workflow with such a result fails with the error type
  `ResultRefused`. Store large data elsewhere and pass a reference.
- **Continue-as-new:** events that the workflow has not consumed go on to the next generation, in the order they arrived.
- History, listing, rerun and schedules of workflows have no HTTP API and are not supported yet.
