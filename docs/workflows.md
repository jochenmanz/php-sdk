# Workflows

A workflow is a process with several steps that survives crashes and deployments. Dapr records every finished step, so after an
interruption the workflow continues where it was, also after days of waiting. Use it for an order that is charged, packed and
shipped, or for a request that somebody has to approve.

You write the workflow as a PHP function. Its steps, the **activities**, are functions too, and they do the real work: calls,
queries, mails.

## A first workflow

```php
// worker.php
require __DIR__ . '/vendor/autoload.php';

use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowWorker;

$registry = new Registry()
    ->workflow('Checkout', static function (WorkflowContext $ctx, array $order): string {
        $receipt = $ctx->callActivity('Charge', $order)->await();
        $ctx->createTimer(10)->await(); // seconds in which the customer may cancel
        $ctx->callActivity('Ship', ['order' => $order, 'receipt' => $receipt])->await();

        return $receipt;
    })
    ->activity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1')
    ->activity('Ship', static function (ActivityContext $ctx, array $shipment): void {
        error_log("shipping {$shipment['order']['item']}");
    });

WorkflowWorker::inProcess($registry)->run(); // until SIGTERM or SIGINT, or stop()
```

The workflow is an ordinary function. `callActivity()` asks for a step, and `await()` waits for it and returns its result.

Start the worker with its sidecar. It needs no web server and no `--app-port`:

```bash
dapr run --app-id shop --dapr-http-port 3500 -- php worker.php
```

Any process that uses a sidecar with the same app ID can start a workflow and follow it, for example a controller of your web
app, or this script:

```php
// start.php
require __DIR__ . '/vendor/autoload.php';

$client = \Dapr\Client\DaprClient::create();
$id = $client->workflow->schedule('Checkout', input: ['item' => 'book']);
$state = $client->workflow->waitForCompletion($id, timeoutSeconds: 120);

echo $state->runtimeStatus->value, ' ', $state->getOutput(), "\n"; // COMPLETED receipt-1
```

```bash
DAPR_HTTP_PORT=3500 php start.php
```

The state store needs the metadata `actorStateStore: "true"`, because Dapr stores workflows as actors. The one that `dapr init`
creates has it.

Inputs and results travel as JSON: arrays stay arrays, and an object arrives as an array of its public properties, unless you
[name its class](#typed-results). A step gets its input as it is at the call, so you may change the object afterwards.

## Typed results

Name the class of a result with `as`, as in [the client](client.md#typed-values). Your editor and static analysis then know the
type too:

```php
$receipt = $ctx->callActivity('Charge', $order, as: Receipt::class)->await(); // Receipt|null
```

- `callActivity()`, `callChildWorkflow()` and `waitForExternalEvent()` accept `as`. An activity reads its input with
  `$ctx->getInput(Order::class)`, and `$client->workflow->getState($id)->getOutput(Receipt::class)` reads the output of the workflow.
- A result that is `null` stays `null`. Any other that does not fit throws an `InvalidArgumentException` into the workflow. The step
  is not retried, because it succeeded.
- You can add, change or remove `as` while instances are running, as long as the workflow
  [takes the same steps](#rules-for-workflow-code) afterwards.

## Rules for workflow code

Dapr does not store the variables of your function. To continue a workflow, the worker **runs the function again from the
start**, and each `await()` returns the result that was recorded. So the function must do the same every time:

1. **No side effects and nothing that changes.** No clock, random numbers, environment variables, files, database or network, not
   even in `finally`. Do this in activities.
2. **Take time and IDs from the context:** `$ctx->getCurrentDateTime()` and `$ctx->getRandomId('order')`. Every call of
   `getRandomId()` returns another ID, also after `continueAsNew()`, and the same one when the function runs again. It is
   unique, but not a secret.
3. **Decide only by the input and by results** of steps.
4. **Wait only with `await()`, in the workflow function or a function that it calls.** It does not work inside `Concurrent::all()`,
   `Amp\async()` or another fiber; use [`whenAll()`](#several-steps-at-the-same-time). Nothing else may suspend the workflow,
   such as `Amp\delay()`. The workflow fails otherwise, even if it catches the error.
5. **Do not reorder, rename or remove steps** while instances are running, or they fail with a
   `NonDeterministicWorkflowException`. See [Changing a workflow](#changing-a-workflow).

An activity may do anything. Dapr runs it **at least once**: if the worker crashes after the work but before the confirmation, the
activity runs again. So give outside systems a key by which they recognize the repetition:

```php
use Dapr\Workflow\ActivityContext;

final readonly class Charge
{
    public function __construct(
        private PaymentGateway $payments,
    ) {}

    public function __invoke(ActivityContext $ctx, array $order): string
    {
        return $this->payments->charge($order, idempotencyKey: $ctx->getTaskExecutionId());
    }
}
```

`getTaskExecutionId()` stays the same for every repetition and [retry](#retry-policies) of a call. It is not a secret.

## Running a worker

### Where the work runs

`inProcess()` runs workflows and activities in the worker itself. `dispatchingTo()` passes each step to your web server:

| | `WorkflowWorker::inProcess($registry)` | `WorkflowWorker::dispatchingTo('http://127.0.0.1:8080')` |
| --- | --- | --- |
| The work runs in | the worker | your web server, one request per step |
| At the same time | `concurrency` steps (1 by default), and only while they wait for the SDK | `concurrency` steps (8 by default), each in a PHP worker of its own |
| New code after | a restart of the worker | the next request |
| Good for | activities that wait for the SDK or are short, a container of its own | activities that block or compute, php-fpm |

For `dispatchingTo()`, register the same workflows in the web app:

```php
$handler = new \Dapr\AppCallback\DaprAppBuilder()->workflows($registry)->build();
```

- Set the same [`APP_API_TOKEN`](deployment.md#tokens) for app, worker and sidecar. The worker signs its requests with it, and the
  app refuses all others. To use another secret, pass `secret:` to both methods.
- Keep `concurrency` below the number of PHP workers. A step may take an hour (`timeout`), so check the request timeout of
  your web server too.
- An activity that ends with a `500` five times fails with the error type `AppCrashed`.
- A step of the workflow function itself that ends in a fatal PHP error, such as the memory limit with a long history, does not
  fail the instance: a broken deployment would otherwise end every running workflow. The worker tries it five times and then
  reconnects, which also interrupts the activities in progress. After five such rounds in quick succession it exits, so one such instance
  holds up all others. Find it in the error log of the web server, then deploy a fix or call
  `$client->workflow->terminate($id)`.
- Switch `display_errors` off, as in every production setup. With it, PHP answers a fatal error with `200`, and the worker stops
  at once because it takes the answer for that of another app.

### Classes and dependencies

A workflow or activity can be an invokable class, registered by name: `->activity('Charge', Charge::class)`. It is built anew
for every step, so do not keep anything in its properties.

In Symfony and Laravel, classes come from the container. Name them in the configuration, and start the worker with a command:

```yaml
# Symfony: config/packages/dapr.yaml. In Laravel, the same keys are in config/dapr.php
dapr:
  workflows: { Checkout: App\Workflow\Checkout }
  activities: { Charge: App\Workflow\Charge, Ship: App\Workflow\Ship }
```

```bash
php bin/console dapr:workflows                                                # Symfony
php artisan dapr:workflows --dispatch=http://127.0.0.1:8080 --concurrency=8   # Laravel
```

In plain PHP, a class name works only if its constructor has no required parameters. Otherwise pass an object,
`->activity('Charge', new Charge($payments))`, or give the registry an adapter for your container, the
[same as for actors](actors.md#dependencies):

```php
use Dapr\Bridge\Psr11\Psr11ObjectFactory;
use Dapr\Workflow\Registry;

$registry = new Registry(new Psr11ObjectFactory($container));
```

For how to run a worker in production, see [Workers](deployment.md#workers).

## Managing instances

Any process that uses a sidecar with the app ID of the worker can do this. It may even be written in another language:

```php
use Dapr\Workflow\WorkflowStatus;

$state = $client->workflow->getState($id);
if ($state->runtimeStatus === WorkflowStatus::Failed) {
    echo $state->getFailureMessage();
}
```

| Method | Use |
| --- | --- |
| `schedule($name, $input, $instanceId, $startAt)` | Starts an instance and returns its ID. Dapr chooses the ID if you pass none. With `$startAt` it [starts later](#starting-later). |
| `getState($id)` | Status, output (`getOutput()`), failure and custom status |
| `waitForStart($id)`, `waitForCompletion($id)` | Ask repeatedly until the status is reached. Throw `WaitTimedOut` after `timeoutSeconds` (60 and 300 by default) |
| `raiseEvent($id, $name, $data)` | Sends an [event](#waiting-for-an-event) |
| `suspend($id)`, `resume($id)` | Pause and continue |
| `terminate($id)` | Ends an instance for good |
| `purge($id)` | Deletes a finished instance with its history |

The status `Stalled` means that the workers lack the code of this instance, see [Changing a workflow](#changing-a-workflow).

### Starting later

```php
$id = $client->workflow->schedule('SendReminder', ['order' => 7], startAt: new DateTimeImmutable('+1 day'));
```

Until then the instance has the status `Pending`. An event that you send it, or `suspend()` and `resume()`, start it early. If
it must not run before its time, let the workflow itself wait with `createTimer()`. `waitForStart()` gives up after 60 seconds,
so pass a longer `timeoutSeconds`. `startAt` uses the gRPC port of the sidecar.

### Workflows of another app

`forApp()` gives you the same methods for the workflows of another app, for example in an admin tool:

```php
$orders = $client->workflow->forApp('orders');
$id = $orders->schedule('Checkout', ['item' => 'book']);
$orders->raiseEvent($id, 'approved');
$state = $orders->waitForCompletion($id);
```

Both apps must be in the same namespace, and a worker of the other app must be connected. Once the other app has a
[`WorkflowAccessPolicy`](https://docs.dapr.io/operations/security/workflow-access-policy/), it decides who may do what. Listing
instances and reading their history works only in the app that owns them.

### History and rerun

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

The operations in this section use the gRPC port of the sidecar.

`listInstanceIds()` iterates over the instances of the app, including finished ones that have not been purged. It fetches
pages as needed, so stopping early saves requests. Child workflows are included. The state store must be able to list its
keys, which Dapr reports as an error otherwise:

```php
foreach ($client->workflow->listInstanceIds(prefix: 'order-') as $id) {
    $state = $client->workflow->getState($id);
}
```

## Waiting for an event

A workflow can wait for something from outside, such as an approval:

```php
use Dapr\Workflow\ExternalEventTimeoutException;

try {
    $approval = $ctx->waitForExternalEvent('approved', timeoutSeconds: 3600)->await();
} catch (ExternalEventTimeoutException) {
    return 'nobody answered';
}
```

Send it from any process with `$client->workflow->raiseEvent($id, 'approved', ['by' => 'ada'])`. Names of events match in any
case. An event that arrives before the workflow waits for it is kept.

## Several steps at the same time

A method such as `callActivity()` schedules the work at once and returns a `Task`. `await()` waits for it. So schedule several
tasks first, and wait for all of them, or for the first:

```php
$tasks = [];
foreach ($input['orders'] as $id => $order) {
    $tasks[$id] = $ctx->callActivity('Ship', $order);
}
$receipts = $ctx->whenAll($tasks)->await(); // ['A-1' => ..., 'B-7' => ...]

$approval = $ctx->waitForExternalEvent('approved');
$deadline = $ctx->createTimer(3600);
$winner = $ctx->whenAny([$approval, $deadline])->await();
if ($winner === $deadline) {
    // timed out
} else {
    $data = $winner->getResult();
}
```

- `whenAll()` returns the results under the keys of the input. If a task fails, it throws that failure at once.
- `whenAny()` returns the `Task` that finished first, also when it failed. `getResult()` returns its value or throws its failure.
  The other tasks keep running, and you can still wait for them.
- Both accept each other, but a task may appear only once.
- `createTimer()` takes seconds, a `DateInterval`, or a time calculated from `$ctx->getCurrentDateTime()`.

## Failures

A failed activity or child workflow throws a `TaskFailedException` into the workflow:

```php
use Dapr\Workflow\TaskFailedException;

try {
    $ctx->callActivity('Charge', $order)->await();
} catch (TaskFailedException $e) {
    $declined = $e->errorType === CardDeclined::class; // also errorMessage, taskName, innerFailure
}
```

Without the `catch`, the workflow fails. The exception class is a name here, not an object, because the activity ran elsewhere.
If the worker does not know the activity, the name is `Dapr\Workflow\NotRegisteredException`.

### Retry policies

```php
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskFailedException;

$policy = new RetryPolicy(
    maxAttempts: 5,           // including the first one
    firstRetryInterval: 1,    // seconds or a DateInterval
    backoffCoefficient: 2.0,  // each pause is twice as long as the one before ...
    maxRetryInterval: 30,     // ... up to this
    retryTimeout: 300,        // no new attempt after this time
    handle: static fn(TaskFailedException $e): bool => $e->errorType !== InvalidOrder::class,
);
$receipt = $ctx->callActivity('Charge', $order, retryPolicy: $policy)->await();
```

The pauses are durable: they survive a restart. `handle` decides whether a failure is worth another attempt. It is workflow code,
so the [rules](#rules-for-workflow-code) apply. After the last attempt, the workflow gets the last failure.

An activity can also decide itself. A `Dapr\Workflow\NonRetriableException` ends the attempts, whatever the policy says:

```php
$registry->activity('Charge', static function (ActivityContext $ctx, array $order): string {
    if ($order['amount'] <= 0) {
        throw new \Dapr\Workflow\NonRetriableException('Nothing to charge.');
    }

    return 'receipt-1';
});
```

### Cleaning up with `finally`

A `finally` block may call activities, for example to release what the workflow has reserved:

```php
$ctx->callActivity('Reserve', $order)->await();
try {
    $ctx->callActivity('Charge', $order)->await();
    $ctx->callActivity('Ship', $order)->await();
} finally {
    $ctx->callActivity('Release', $order)->await();
}
```

Dapr records and runs `Release` when the workflow really leaves the `try` with a result or an error. It does not after
[`continueAsNew()`](#long-running-workflows), nor when somebody terminates the instance, so clean up before you call
`continueAsNew()`.

PHP runs the block more often than that: each time the workflow starts to wait inside the `try`, the turn ends, PHP removes the function from memory, and that runs its
`finally` blocks. Nothing that such a run asks of Dapr is recorded, and its errors are dropped. Therefore:

- **Only call steps in the block**, no other side effects. As everywhere in a workflow, they would happen several times.
- **Expect `null`.** In such a run, `await()` returns `null` at once, whatever the type of the result says, and the rest of the
  block runs too. `$ctx->isReplaying()` is `true`, so `if (!$ctx->isReplaying())` keeps your logs clean.
- **Never wait in a loop there**, such as `while (!$ctx->callActivity('IsClean')->await())`. The condition cannot come true in such a
  run. After 1,000 waits `await()` throws an error that ends the block. If the workflow catches every error and tries again,
  PHP offers nothing to stop it but the end of the process. After 100,000 waits the SDK ends it with status 1 and names the
  instance in the error log. Under Swoole it uses a fatal error about memory instead, and the other requests in the same worker
  process are lost. Swoole starts a new one if `worker_num` is at least 2. The SDK cannot stop a loop that never gets to an
  `await()`, so such a loop blocks the worker. Dapr delivers the turn again, so correct the workflow, or terminate the instance.
  Poll in an activity or in the `try` instead.
- **Do not `return` in the block.** The workflow would go on after it in such a run, although nothing is recorded any more. PHP 8.6
  warns about it.
- **Do not store `Fiber::getCurrent()` outside the workflow.** PHP could not remove the function then, and the block would run
  at some later time.

## Child workflows

A workflow can start another one and wait for its result. Retry policies work as for activities:

```php
$shipment = $ctx->callChildWorkflow('Ship', $order, retryPolicy: new RetryPolicy(3, firstRetryInterval: 5))->await();
```

Each attempt is an instance of its own, with an ID that Dapr can tell apart. If you choose the `instanceId` yourself, all
attempts share it, so leave it out when you use a retry policy.

### In another app

An activity or child workflow can run in another Dapr app, which may be written in another language:

```php
$receipt = $ctx->callActivity('Charge', $order, appId: 'payments')->await();
$shipment = $ctx->callChildWorkflow('Ship', $order, appId: 'warehouse')->await();
```

The other app needs a workflow worker that has the activity or workflow. Results, failures and
[retry policies](#retry-policies) work as they do within one app. Both apps must be in the same namespace and use the same
Dapr placement service (the part of Dapr that knows where actors run) and the same state store for workflows.

If the other app has no connected worker, Dapr cannot hand the call over and holds back the whole workflow, including its
timers and everything else it does in that turn. It continues once the other app is available.

### Sharing the history

An activity or child workflow sees only its input. With `propagateHistory` it can also read which steps led to the call, for
example to ship only what was really checked:

```php
use Dapr\Workflow\HistoryPropagation;

$registry->workflow('Checkout', static function (WorkflowContext $ctx, array $order): mixed {
    $ctx->callActivity('CheckFraud', $order)->await();

    return $ctx->callChildWorkflow('Ship', $order, propagateHistory: HistoryPropagation::OwnHistory)->await();
});

$registry->workflow('Ship', static function (WorkflowContext $ctx, array $order): mixed {
    $caller = array_last($ctx->getPropagatedHistory()); // null when the caller shares nothing
    if ($caller?->workflowName !== 'Checkout' || $caller->completionOf('CheckFraud')?->getResult() !== 'passed') {
        throw new \RuntimeException('This order was not checked.');
    }

    return $ctx->callActivity('Pack', $order)->await();
});
```

- `OwnHistory` shares the steps of the calling workflow. `Lineage` adds what that workflow has received from its own caller,
  so the list holds one entry per workflow, the caller last.
- An entry has `appId`, `instanceId`, `workflowName` and [`events`](#history-and-rerun). `completionOf()` finds the last call
  of an activity or child workflow, and returns `null` unless it succeeded.
- `ActivityContext` has the same method. Every [retry](#retry-policies) gets the history too.
- After `continueAsNew()`, the last entry is the workflow's own previous run. With `OwnHistory` the caller is no longer in the
  list, and with `Lineage` the list grows by an entry per run. So read what you need in the first run, and pass it on in the
  new input.
- Dapr vouches for the history only when
  [history signing](https://docs.dapr.io/developing-applications/building-blocks/workflow/workflow-history-signing/) is on.
- The shared history counts toward the [size limit](#limits).

### Without waiting for it

`scheduleNewWorkflow()` starts an independent workflow:

```php
$id = $ctx->scheduleNewWorkflow('SendNewsletter', ['issue' => 7], startAt: $ctx->getCurrentDateTime()->modify('+1 hour'));
```

It returns the instance ID at once, so there is nothing to wait for. Neither its result nor a failure comes back, and
terminating this workflow does not end it. The method also accepts `appId` and `instanceId`.

In rare cases, such as a crash at the wrong moment, the workflow starts twice. If that matters, pass an `instanceId` that is unique to its purpose, such as `"invoice-{$orderId}"`.
Dapr drops the start of an instance that is still running, and replaces one that has finished.

To send an event to another running workflow, call `$client->workflow->raiseEvent()` in an activity.

## Tools of an MCP server

An [MCP](https://modelcontextprotocol.io/) server offers tools: functions with a name and a schema for their arguments, usually
meant for language models. Describe such a server to Dapr, and each tool becomes a workflow that you call like any other. Dapr
keeps the connection and the credentials:

```yaml
# next to your components
apiVersion: dapr.io/v1alpha1
kind: MCPServer
metadata:
  name: weather
spec:
  endpoint:
    streamableHTTP:
      url: https://mcp.example.com/weather
```

The name of the workflow contains the name of the server, `weather`, and that of the tool, `forecast`:

```php
use Dapr\Workflow\WorkflowContext;

$registry->workflow('Forecast', static function (WorkflowContext $ctx, string $city): string {
    $result = $ctx->callChildWorkflow('dapr.internal.mcp.weather.CallTool.forecast', ['arguments' => ['city' => $city]])->await();
    if ($result['isError'] ?? false) {
        throw new \RuntimeException($result['content'][0]['text'] ?? 'The tool failed.');
    }

    return $result['content'][0]['text'];
});
```

- **Errors:** a failure of the tool, also a timeout, is a normal result with `isError`. The workflow does not fail by itself. Like an
  activity, a tool may run more than once.
- **Without a workflow of your own:** start the same name with `$client->workflow->schedule()`. That needs no workflow worker.
- **For a language model:** the workflow `dapr.internal.mcp.weather.ListTools` returns all tools. Bring them into the form that
  [`converse()`](building-blocks.md#conversation) expects:

  ```php
  $tools = array_map(static fn(array $tool): array => ['function' => [
      'name' => $tool['name'],
      'description' => $tool['description'] ?? '',
      'parameters' => $tool['inputSchema'],
  ]], $result['tools']);
  ```

- **Startup:** the sidecar reads the tools once, when it starts, and does not start if it cannot. With `ignoreErrors: true` under
  `spec` it does, but without these workflows.
- **Stalled workflows:** in Dapr 1.19 they do [not continue](#changing-a-workflow) after a change of the workers while the sidecar has
  an MCP server. Restart the sidecar as well, or give the MCP server to the sidecar of another app with `scopes`.

For authentication, see [Dapr's guide](https://docs.dapr.io/developing-ai/mcp/).

## Long-running workflows

A workflow that runs forever, such as a monitor, would collect an endless history. `continueAsNew()` starts it again with a new
input and an empty history. The instance keeps its ID, and events that were not consumed are kept:

```php
$registry->workflow('Monitor', static function (WorkflowContext $ctx, array $target): void {
    $healthy = $ctx->callActivity('Check', $target)->await();
    $ctx->createTimer($healthy ? 600 : 60)->await();
    $ctx->continueAsNew($target);
});
```

To show others how far a workflow is, call `$ctx->setCustomStatus('waiting for approval')`. They read it with
`$client->workflow->getState($id)->getCustomStatus()`, also after the workflow has failed.

## Changing a workflow

A running instance runs its function again with the code you deploy, so the steps it has already taken must stay the same.
Activities can change freely. For the workflow itself there are two ways.

**A patch** guards a small change:

```php
$registry->workflow('Checkout', static function (WorkflowContext $ctx, array $order): mixed {
    if ($ctx->isPatched('fraud-check')) {
        $ctx->callActivity('CheckFraud', $order)->await();
    }

    return $ctx->callActivity('Charge', $order)->await();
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
the status `WorkflowStatus::Stalled` and continues once you replace the worker with one that has the code. Stop the old
worker first: Dapr looks at the instance again only after every worker of the sidecar has disconnected.

## Testing

`WorkflowTester` runs workflows in a unit test, without Dapr and without waiting. See [Testing](testing.md#workflows).

## Limits

- **Size:** inputs, results and the history of an instance must stay below the message limit of the sidecar, 4 MiB unless you
  set `--max-body-size`. A larger result fails with the error type `ResultRefused`. Store large data elsewhere and pass a
  reference.
- **Schedules:** Dapr 1.19 cannot start workflows on a schedule. Start them from a [job](building-blocks.md#jobs).
- **Blocking activities:** in-process, an activity may block for as long as it needs, for example in a database query. Nothing else runs
  in that worker meanwhile, so give long ones to several workers or to your web server.
- **Lost connections:** results can only be reported over the connection that delivered the work. When it closes, the worker
  cancels the running activities, `TaskCancelled` is thrown at their next SDK call, and Dapr delivers them again.
- **Proxies:** a proxy between worker and sidecar must allow at least two concurrent HTTP/2 streams per connection.
