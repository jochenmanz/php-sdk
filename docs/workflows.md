# Workflows

A workflow is a durable generator function whose progress Dapr persists so it can resume after a crash or deployment.
Its steps—activities—perform the side effects. You write both in PHP, run them in a worker, and start or control
instances from any process via `$client->workflow`.

## Writing a workflow

A workflow is a generator that requests work from its context and yields to await the result:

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

Class-based handlers are resolved fresh for every activity execution and workflow turn (or returned as configured by
your container). Do not store state on them: the next turn may execute in a different process.

Inputs and results serialize as JSON, so arrays stay arrays and objects become arrays of their public properties.

## Running a worker

A worker is a long-running process alongside the sidecar:

```php
use Dapr\Workflow\Runtime\WorkflowWorker;

WorkflowWorker::inProcess($registry)->run(); // until stop(), or SIGTERM or SIGINT with ext-pcntl
```

```bash
dapr run --app-id shop -- php worker.php
```

It connects to the sidecar via `DAPR_GRPC_ENDPOINT`, or `localhost:$DAPR_GRPC_PORT` (default `50001`), which `dapr run`
sets automatically. This is the only part of the SDK that uses gRPC, because Dapr exposes workflow work-item streams
exclusively over gRPC. The worker needs no gRPC extension or extra package. `DAPR_API_TOKEN` is sent when configured.

The sidecar and any proxy must allow at least two concurrent HTTP/2 streams on one connection. One stays open for
incoming work while the other reports results. The worker stops if the peer advertises a lower limit.

The worker reconnects automatically after a dropped connection. After five consecutive failures, or if the sidecar
rejects the token, `run()` throws; let a process manager such as systemd, Supervisor, or Kubernetes restart it. Like
actors, the sidecar's state store requires `actorStateStore: "true"`.

### Where the work runs

| | `WorkflowWorker::inProcess($registry)` | `WorkflowWorker::dispatchingTo('http://127.0.0.1:8080')` |
| --- | --- | --- |
| Execution | Inside the worker process | On your app's web server (one HTTP request per work item) |
| Parallelism | Up to `concurrency` (default 1), only while awaiting SDK I/O | Up to `concurrency` (default 8), each in its own PHP worker |
| Code reloads | On worker restart | On the next request |
| Best for | Lightweight or infrequent activities, dedicated containers | Blocking or CPU-bound activities, php-fpm deployments |

For dispatched execution, register the same workflows in the app:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()->workflows($registry)->build();
```

`DaprAppHandler` then serves `POST /dapr/workflow/work-item`. Configure the same `APP_API_TOKEN` on the app, worker,
and sidecar: the worker signs every work item with it, and the app rejects unsigned or mismatched requests. The raw token
alone would be insufficient because the sidecar also attaches it to service-invocation calls from other apps. To use a
dedicated secret, pass `secret:` to both `dispatchingTo()` and `workflows()`.

Keep `concurrency` below your PHP worker count. A work-item request may run for up to an hour (`timeout:`), so adjust
web server timeouts accordingly. Install `ext-curl` for concurrent HTTP dispatch. Without it, each HTTP request blocks
the worker, including other activities and the work-item stream.

The worker makes up to five dispatch attempts per session. A transient outage then ends the session so the sidecar can
redeliver the item. Five HTTP 500 responses fail an activity with `AppCrashed`. HTTP 413 fails the item with
`RequestTooLarge`. Authentication errors, missing routes and repeatedly invalid responses stop the worker so the
configuration can be corrected. A response must match the request's kind, instance, completion token and activity ID
when present.

### Symfony and Laravel

Map names to invokable services or classes in Symfony's `dapr` config or Laravel's `config/dapr.php`:

```yaml
dapr:
  workflows: { Checkout: App\Workflow\Checkout }
  activities: { Charge: App\Workflow\Charge, Ship: App\Workflow\Ship }
```

Then start the worker. Without `--dispatch`, it executes work items in-process:

```bash
php artisan dapr:workflows --dispatch=http://127.0.0.1:8080 --concurrency=8   # Laravel
php bin/console dapr:workflows --dispatch=http://127.0.0.1:8080               # Symfony
```

## Managing instances

Starting, inspecting, and controlling instances uses HTTP and requires no worker in the same process or language:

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

The timeout bounds polling: no delay between status checks exceeds it. A status request already in flight when the
timeout expires is still awaited (within the client's request timeout) and returned if it shows the instance completed.

For running instances use `raiseEvent()`, `suspendWorkflow()`, `resumeWorkflow()` or `terminateWorkflow()`. Use `purgeWorkflow()` after completion.

`getWorkflowState()` reports `WorkflowStatus::STALLED` when Dapr has stopped an instance until its workers are replaced (see
[Changing a workflow](#changing-a-workflow)). It is not final. An unrecognized runtime status throws a `Dapr\Exceptions\DaprException` naming the status.

### History and rerun

Dapr offers these operations only over gRPC, so the sidecar's gRPC port must be reachable (`DAPR_GRPC_ENDPOINT`, or
`DAPR_GRPC_PORT` on localhost). They need no worker in the same process and no PHP extension.

`getHistory()` returns every recorded step of an instance, for example to find out why it failed. `rerun()` then starts a
new instance from one of those steps: results recorded before it are reused, and the step and everything after it run
again.

```php
$history = $client->workflow->getHistory($id);
foreach ($history as $event) {
    printf("%s %s %s\n", $event->timestamp->format('H:i:s'), $event->type, $event->name ?? $event->failure ?? '');
}

$failed = array_find($history, static fn($event): bool => $event->type === 'taskFailed');
if ($failed !== null) {
    $newId = $client->workflow->rerun($id, $failed->scheduledId);
    // To give the step another input instead: rerunWithInput($id, $failed->scheduledId, ['card' => 'other'])
}
```

- `$event->id` identifies a scheduled activity, child workflow or timer. A completion or failure refers to it through
  `$event->scheduledId`. `getInput()` and `getResult()` return the recorded payloads and accept a class to hydrate.
- Only finished instances can be rerun, and no child workflows: rerun their parent instead. The original instance stays
  unchanged.
- `rerunWithInput()` works for activities and child workflows, but not for timers, which have no input.

`listInstanceIds()` iterates over the instances of the app, including finished ones that have not been purged. It fetches
pages as needed, so stopping early saves requests. Child workflows are included. The state store must be able to list its
keys, which Dapr reports as an error otherwise:

```php
foreach ($client->workflow->listInstanceIds(prefix: 'order-') as $id) {
    $state = $client->workflow->getWorkflowState($id);
}
```

## Determinism rules

The engine replays your workflow function from the start on every turn, resolving yielded tasks from recorded history.
Workflow code must make the same calls in the same order on every replay:

1. Sequence IDs come only from workflow calls: `callActivity`, `callChildWorkflow`, `scheduleNewWorkflow`, `createTimer`,
   `waitForExternalEvent` with a timeout, completion, and retries of a call with a [retry policy](#retry-policies)
   (each retry takes one ID for its timer and one for the next attempt). `whenAll` and `whenAny` take none.
2. Never read the wall clock, random numbers, environment variables, files or network directly in workflow code. Use
   `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and put side effects in activities.
3. Decisions affecting which calls are made—including a retry policy's `handle` predicate—must be pure functions of
   workflow input and task results.
4. Do not change the order, kind or name of calls while instances are in flight; a mismatch fails the workflow
   with `NonDeterministicWorkflowException`. See [Changing a workflow](#changing-a-workflow).

PHP runs `finally` when it releases a suspended generator. The worker discards actions and errors from that cleanup
until the workflow reaches the block during execution. Keep external effects in activities even inside `finally`.

A timer delay must be finite and its deadline must fall in years 0001 through 9999 UTC. An invalid deadline throws
`InvalidArgumentException`. Awaiting an older result leaves the workflow clock at the latest point already reached.

See also [Replay-stable random IDs](#replay-stable-random-ids).

## Changing a workflow

A running instance replays its history against the code you deploy, so the calls it has already made must stay the same.
Activities can change freely. For the workflow itself there are two ways to keep running instances working.

**A patch** guards a small change:

```php
$registry->workflow('Checkout', static function (WorkflowContext $ctx, array $order): \Generator {
    if ($ctx->isPatched('fraud-check')) {
        yield $ctx->callActivity('CheckFraud', $order);
    }

    return yield $ctx->callActivity('Charge', $order);
});
```

`isPatched()` returns `true` for an instance that gets here for the first time with the new code, and `false` for one that
had already passed this point. The answer stays the same until the instance continues as new, so use a new name for every
change. Once no
instance from before the patch is left, remove the guard and keep the new code. Until instances that took the patch have
finished too, call `$ctx->isPatched('fraud-check')` in its old place, because Dapr expects each instance to ask for the
patches it took. Ask in the workflow itself, not in the `handle` of a [retry policy](#retry-policies).

**Named versions** suit larger changes, because each version is a workflow of its own:

```php
$registry->versionedWorkflow('Checkout', [
    'v1' => CheckoutV1::class, // instances that started with it
    'v2' => CheckoutV2::class, // the last one: new instances
]);
```

- An instance keeps the version it started with, and so does a [rerun](#history-and-rerun) of it. After `continueAsNew()`
  it takes the current one. Child workflows choose their version by the same rules, independently of their parent.
- Instances started before the workflow had versions run the version `''`: `['' => Checkout::class, 'v2' => ...]`.
- Remove a version once all of its instances have finished.
- In Symfony and Laravel, write the versions into the configuration: `Checkout: { v1: App\Workflow\CheckoutV1, v2: ... }`.
- `isPatched()` does not work inside a named version, because Dapr 1.19 forgets the version of an instance once it records
  a patch. Add another version instead.

If a worker lacks the version or a patch of an instance, for example after a rollback, the instance does not fail. It gets
the status `WorkflowStatus::STALLED` and continues once you replace the worker with one that has the code. Stop the old
worker first: Dapr looks at the instance again only after every worker of the sidecar has disconnected.

## Testing a workflow

`Dapr\Testing\WorkflowTester` runs workflows in a unit test, without Dapr and without waiting. It uses the engine of the
worker and replays the workflow on every turn, so code that is not deterministic fails in the test as well:

```php
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\Runtime\ActivityContext;

$tester = new WorkflowTester($registry)
    ->fakeActivity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1');

$checkout = $tester->start('Checkout', ['id' => 7]); // runs until it waits for an event or a timer
$checkout->raiseEvent('approved');
$checkout->finish(); // fires the remaining timers one after the other

self::assertSame('receipt-1', $checkout->output());
self::assertSame(['id' => 7], $tester->activityCalls('Charge')[0]->input);
```

- `$registry` holds your real workflows and activities. Fake the activities with side effects, and those of other apps.
  `fakeWorkflow()` does the same for child workflows. A fake that throws makes the call fail, except that a failed PHPUnit
  assertion in a fake ends the test.
- Activities take no time in the test. To test a timeout, let the workflow wait for an event that does not come.
- `$tester->advance(3600)` lets an hour pass instead of finishing the workflow, for example to test a timeout.
- `$checkout->status()`, `failure()` and `customStatus()` tell how it went. `$tester->instances('Ship')` finds child
  workflows and workflows that were started independently.
- `$tester->deploy($newRegistry)` replaces the code while workflows are running. Use it to test that a
  [changed workflow](#changing-a-workflow) still serves the instances that are under way.
- In Symfony and Laravel, take the `Dapr\Workflow\Runtime\Registry` from the container.

The tester does not check sizes, access policies or whether another app has the workflow that you call.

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

## Other apps and independent workflows

An activity or child workflow can run in another Dapr app, which may be written in another language:

```php
$receipt = yield $ctx->callActivity('Charge', $order, appId: 'payments');
$shipment = yield $ctx->callChildWorkflow('Ship', $order, appId: 'warehouse');
```

The other app needs a workflow worker that has the activity or workflow. Results, failures and
[retry policies](#retry-policies) work as they do within one app. Both apps must be in the same namespace and use the same
Dapr placement service and the same state store for workflows.

If the other app has no connected worker, Dapr cannot hand the call over and holds back the whole workflow, including its
timers and everything else it does in that turn. It continues once the other app is available.

`scheduleNewWorkflow()` starts a workflow that this one does not wait for:

```php
$id = $ctx->scheduleNewWorkflow('SendNewsletter', ['issue' => 7], startAt: $ctx->getCurrentDateTime()->modify('+1 hour'));
```

It returns the instance ID at once, so there is nothing to yield. Neither its result nor a failure comes back, and
terminating this workflow does not end it. If this workflow fails later in the same turn, the other one starts nevertheless.
The method also accepts `appId` and `instanceId`.

Like activities, started workflows are at-least-once: Dapr may repeat a turn, and the workflow then starts again. If that
matters, make the workflow idempotent and pass an `instanceId` that is unique to its purpose, such as `"invoice-{$orderId}"`.
Dapr drops the start of an instance that is still running, and replaces one that has finished.

To send an event to another running workflow, call `$client->workflow->raiseEvent()` in an activity.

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

A confirmed message-size rejection becomes a non-retriable `ResultRefused` failure. Quota exhaustion triggers a
reconnect, and a rejected API token stops the worker. Stale or already-completed results are logged and skipped.

Results can only be reported over the connection that delivered the work item. When that connection closes, the worker
cancels in-flight work: `TaskCancelled` is thrown at the next SDK call or `Concurrent::delay()`, allowing `finally`
blocks to run. Code that never suspends runs to completion and its result is discarded; the sidecar then redelivers the
task.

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

- **Size:** Inputs, results, or histories exceeding the sidecar's limit (4 MiB by default, `--max-body-size`) cannot be
  delivered. An activity or workflow returning an oversized result fails with error type `ResultRefused`. Store large
  payloads externally and pass a reference.
- **Continue-as-new:** Unconsumed external events carry over to the next generation in arrival order.
- Workflow schedules are not supported: Dapr 1.19.0 does not serve them. Start a workflow from a [job](building-blocks.md#jobs)
  instead.
