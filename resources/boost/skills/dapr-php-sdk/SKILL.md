---
name: dapr-php-sdk
description: Build PHP apps on Dapr with the dapr/php-sdk package (2.x). Use when writing or changing PHP code that calls a Dapr sidecar (state, pub/sub, service invocation, secrets, bindings, configuration, locks, jobs, cryptography, conversation), receives Dapr callbacks (subscriptions, input bindings, jobs, invoked methods), hosts or calls virtual actors, writes, runs or manages Dapr workflows, or tests such code, in plain PHP, Symfony or Laravel.
license: Apache-2.0
---

# Building with the Dapr PHP SDK

A Dapr app consists of two processes: your PHP application and a **sidecar** (`daprd`) running alongside it. Traffic
flows both ways:

- **Client calls**: PHP calls the sidecar through `Dapr\Client\DaprClient`.
- **Callbacks**: the sidecar calls PHP to deliver events, jobs, invocations, and actor calls.
  `Dapr\AppCallback\DaprAppHandler` serves them. The app needs a web server and the sidecar needs its port (`--app-port`).

Requires PHP 8.5+ and Dapr 1.19+. This skill targets version 2.x; check `composer show dapr/php-sdk` first. Version 1.x
has a different API (`Dapr\App`, php-di) and is incompatible. 2.0 is not released yet; install it from its repository:

```bash
composer config repositories.dapr-php-sdk git https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main
```

## Choose the building block

| Use case | API | Direction |
| --- | --- | --- |
| Store and read data by key | `$client->state` | call |
| Publish domain events | `$client->pubsub->publish()` | call |
| Consume events | a `TopicHandler` with `#[Subscription]` | callback |
| Consume events without a web server | the same handler, run by `TopicWorker::inProcess($handler)->run()` or `dapr:topics`; start its sidecar without `--app-port` | worker |
| Invoke another app and await the response | `$client->invoke` | call |
| Serve calls from other apps | `DaprAppBuilder::invocation()`, or `invocations` in Symfony/Laravel config | callback |
| Schedule delayed or recurring work | `$client->jobs->schedule()` and `DaprAppBuilder::job()` | both |
| Keep per-entity state with turn-based access | an actor | both |
| Host actors without a web server | the same handler, run by `ActorWorker::inProcess($handler)->run()` or `dapr:actors`; its sidecar must run without `--app-port` | worker |
| Read secrets | `$client->secret` | call |
| Integrate with external systems (mail, queue, cron) | `$client->binding`, `DaprAppBuilder::binding()` | both |
| Read configuration, follow changes | `$client->configuration->get()`, `Dapr\Configuration\ConfigurationWorker` in a long-running process | both |
| Coordinate exclusive access across processes | `$client->lock` | call |
| Run durable multi-step processes across crashes and waits | a workflow served by a `WorkflowWorker` | worker |
| Start, inspect, or steer a workflow | `$client->workflow` | call |
| Call an LLM | `$client->conversation` | call |

**Not supported:** schedules for workflows; start the workflow from a job instead. If something is missing here, look it up in
the [guides](#read-more) and never invent an API.

## Call the sidecar

```php
use Dapr\Client\DaprClient;
use Dapr\State\StateItem;

$client = DaprClient::create(timeout: 10.0, retries: 3); // finds the sidecar itself; inject it in Symfony and Laravel

$client->state->save('statestore', new StateItem('order-1', $order));      // any JSON value or object
$item = $client->state->get('statestore', 'order-1', as: Order::class);    // $item->value (null when missing), $item->etag
$client->state->delete('statestore', 'order-1');

$client->pubsub->publish(pubsubName: 'pubsub', topicName: 'orders', data: $order);
$total = $client->invoke->invoke('billing', 'total', ['id' => 'order-1'], as: Money::class);
$list = $client->invoke->invoke('billing', 'invoices', httpMethod: 'GET', query: ['page' => '2']);
$password = $client->secret->get('vault', 'db')['password'] ?? null;
```

`'statestore'`, `'pubsub'` and `'vault'` are **component names**: they must match `metadata.name` of a Dapr component
YAML file. Look for the project's files before you choose names. `dapr init` creates `statestore` and `pubsub`.

`as:` hydrates JSON into a class via constructor parameters and public properties, including nested classes, backed
enums, and `DateTimeImmutable`. `array` properties remain decoded JSON. Scalar coercion follows PHP rules (`"2"` becomes
`2`), so validate constraints in the constructor and throw `\InvalidArgumentException`.

Schedule work (received by the app's `job()` callback handler):

```php
$client->jobs->schedule('nightly-report', schedule: '@daily', overwrite: true);
$client->jobs->schedule('remind-42', data: ['order' => 42], dueTime: '10m', overwrite: true); // once
```

Run calls concurrently on a single thread without promises:

```php
use Dapr\Concurrency\Concurrent;

[$user, $cart] = Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
);
```

When several processes change one key, send the ETag you read and retry on a conflict. `StrongFirstWrite` also rejects the write
when another process created the missing key in the meantime.

```php
use Dapr\Concurrency\Concurrent;
use Dapr\Consistency\Consistency;
use Dapr\Exceptions\EtagConflict;
use Dapr\State\StateItem;

for ($attempt = 1;; $attempt++) {
    $item = $client->state->get('statestore', 'counter', as: 'int');
    try {
        $next = new StateItem('counter', ($item->value ?? 0) + 1, Consistency::StrongFirstWrite, $item->etag);
        $client->state->save('statestore', $next);
        break;
    } catch (EtagConflict $conflict) {
        if ($attempt === 20) {
            throw $conflict;
        }
        Concurrent::delay(random_int(5, 50 * $attempt) / 1000); // or competing writers collide again
    }
}
```

If many requests change the same key, use an actor instead: it takes them one at a time.

## Receive callbacks

```php
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\AppCallback\TopicHandler;
use Dapr\Exceptions\MalformedPayload;
use Dapr\PubSub\Subscription;

#[Subscription('pubsub', 'orders')] // repeat it for more topics
final class OrderHandler implements TopicHandler
{
    #[\Override]
    public function handle(TopicEvent $event): ?DeliveryStatus
    {
        try {
            $order = $event->dataAs(Order::class); // or $event->event->data for the decoded JSON
        } catch (MalformedPayload) {
            return DeliveryStatus::Drop; // sending it again cannot repair it
        }

        // ... must be idempotent: Dapr delivers at least once. $event->event->id identifies the event.

        return DeliveryStatus::Success; // DeliveryStatus::Retry, or any exception, counts as failed: the event is delivered again
    }
}
```

`deadLetterTopic: 'orders-dead'` captures failed events, but alone allows **only one attempt**. Add a Dapr
`Resiliency` policy to retry before dead-lettering (see `docs/pubsub.md`).

Handler classes get their dependencies through the constructor. In Symfony and Laravel any service works. In plain PHP
`DaprClient` and `Psr\Log\LoggerInterface` are always available; register others with `->service(Mailer::class, $mailer)`.

**Plain PHP** serves everything from one front controller, `public/index.php`. Add a PSR-4 `autoload` entry for your classes to
`composer.json` and run `composer dump-autoload`:

```php
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\Client\DaprClient;
use Dapr\State\StateItem;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../vendor/autoload.php';

$client = DaprClient::create();
$handler = new DaprAppBuilder()
    ->daprClient($client)
    ->subscriber(OrderHandler::class)
    ->invocation('orders', static function (InvocationEvent $call) use ($client): mixed {
        // dataAs() answers 400 by itself when the body does not fit. $call->data is the decoded JSON, or a string if it is none.
        $order = $call->dataAs(Order::class);
        $client->state->save('statestore', new StateItem($order->id, $order));

        return $order; // sent as JSON; null returns an empty 200
    }, httpMethods: ['POST'])
    ->invocation('orders/{id}', static fn(InvocationEvent $call): mixed =>
        $client->state->get('statestore', $call->parameters['id'])->value ?? new Response(404), httpMethods: ['GET'])
    ->job('nightly-report', static function (JobEvent $job): void {
        // $job->data, or $job->dataAs(Report::class)
    })
    ->actors(['Counter' => Counter::class])
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
```

`invocation()`, `job()`, and `binding()` accept a closure, object, or class name (`InvocationHandler`, `JobHandler`,
`InputBindingHandler`, each with one method `handle()` that takes the event). Pass your own routes as a PSR-15 handler to
`->fallback()`. Exceptions of handlers go to PHP's error log unless you pass a PSR-3 logger to `->logger()`.

**Symfony:** add `Dapr\Bridge\Symfony\DaprBundle::class => ['all' => true]` to `config/bundles.php` and create
`config/routes/dapr.php`:

```php
return static function (Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void {
    $routes->import('.', 'dapr');
};
```

Services with `#[Subscription]` are subscribed automatically. Everything else goes into `config/packages/dapr.yaml`:

```yaml
dapr:
  client: { timeout: 10, retries: 3 }
  actors: [{ class: App\Actor\Counter }]         # the type is the short class name unless you add `type:`
  invocations: [{ method: 'orders/{id}', handler: App\Handler\GetOrder, http_methods: [GET] }]
  jobs: [{ name: nightly-report, handler: App\Handler\ReportHandler }]
  bindings: [{ name: cron, handler: App\Handler\CronHandler }]
  workflows: { Checkout: App\Workflow\Checkout }  # invokable classes
  activities: { Charge: App\Workflow\Charge }
```

**Laravel:** add `Dapr\Bridge\Laravel\DaprServiceProvider::class` to `bootstrap/providers.php` and run
`php artisan vendor:publish --tag=dapr-config`. `config/dapr.php` has the same keys, and also needs every class with a
`#[Subscription]`: `'subscriptions' => [App\Dapr\OrderHandler::class]`.

In both, inject `Dapr\Client\DaprClient` and `Dapr\Actors\ActorProxy`.

In both frameworks, exempt Dapr callback routes from user authentication and CSRF protection, and set `APP_API_TOKEN`.
Serve inter-service methods via `invocations`, not ordinary routes, which bypass token verification.

## Actors

One actor instance per ID, one call at a time, with its own persistent state. The state store needs the metadata
`actorStateStore: "true"`.

```php
use Dapr\Actors\Actor;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface] // required: only methods of a marked interface can be called
interface ICounter
{
    public function increment(int $amount): void; // at most one parameter

    public function get(): int;
}

class CounterState // an ordinary class
{
    public int $count = 0; // public, with a default
}

class Counter extends Actor implements ICounter
{
    #[\Override]
    public function increment(int $amount): void
    {
        $this->state(CounterState::class)->count += $amount; // saved when the call returns, rolled back when it throws
    }

    #[\Override]
    public function get(): int
    {
        return $this->state(CounterState::class)->count;
    }
}

$counter = new ActorProxy($client->actor)->get(ICounter::class, 'customer-7', 'Counter');
$counter->increment(5);
```

Register the class: `->actors(['Counter' => Counter::class])`, or `actors` in the framework configuration.

`$this->state(CounterState::class)` loads all public properties and returns the same object for the whole call. Never inject a state
class into the constructor: it would not be saved. Every change is saved, also `$state->items[] = $item` and
`$state->due->modify(...)`; prefer `DateTimeImmutable`. Properties must be public, declared, without hooks and not `readonly`, each
with a default on the property. Store decimals as strings. Put large or rarely used values into a second state class with other properties: only the classes that a call asks
for are loaded, and all are saved together. `$this->saveState()` saves before the call returns, `$this->rollBack()` undoes unsaved
changes.

To call an actor later, use `$this->createReminder(new \Dapr\Actors\Reminder('expire', dueTime: new \DateInterval('P1D')))`, which
survives restarts and calls `remind(string $name, \Dapr\Actors\Reminder $data): void` of the actor. Do not create timers or
reminders in `onActivation()`: it runs before every call and would restart them.

## Workflows

A workflow is a function that waits for its steps with `$task->await()`; never use `yield`, which is refused. Dapr replays it from the start on every turn, so it must be deterministic:
no wall clock, RNG, or I/O. Use `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and place side effects in
activities. Activities are at-least-once; make them idempotent using `$ctx->getTaskExecutionId()`.

```php
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Registry;
use Dapr\Workflow\RetryPolicy;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use Dapr\Workflow\WorkflowWorker;

$registry = new Registry()
    ->workflow('Checkout', static function (WorkflowContext $ctx, array $order): mixed {
        $receipt = $ctx->callActivity('Charge', $order, new RetryPolicy(maxAttempts: 3, firstRetryInterval: 2))->await();
        try {
            $ctx->whenAll(array_map(static fn(array $line) => $ctx->callActivity('Pack', $line), $order['lines']))->await();
        } catch (TaskFailedException) {
            $ctx->callActivity('Refund', $receipt)->await();

            return 'refunded';
        }
        try {
            $approval = $ctx->waitForExternalEvent('approved', timeoutSeconds: 3600)->await();
        } catch (ExternalEventTimeoutException) {
            return 'not approved';
        }

        return ['receipt' => $receipt, 'approval' => $approval];
    })
    ->activity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1')
    ->activity('Pack', PackLine::class)             // an invokable class without constructor parameters
    ->activity('Refund', new RefundOrder($client)); // plain PHP: create a class with dependencies yourself

WorkflowWorker::inProcess($registry)->run(); // a long-running process: dapr run --app-id shop -- php worker.php
```

Results arrive as decoded JSON. For an object with a known type, name its class:
`$receipt = $ctx->callActivity('Charge', $order, as: Receipt::class)->await(); // Receipt|null`

Call `await()` only in the workflow function and the functions it calls, never inside `Concurrent::all()`, `Amp\async()` or a
`Fiber`; run steps in parallel with `whenAll()`. A `finally` block may call activities, but PHP also runs it, unrecorded, whenever
a turn ends inside the `try`: `await()` then returns `null`. So never use the result there without a check, and never wait there
in a loop.

In Symfony and Laravel the container builds workflow and activity classes, with their dependencies.

Blocking or CPU-bound activities stall `inProcess()`. Use `WorkflowWorker::dispatchingTo('http://127.0.0.1:8080')` and
register the same workflows in the app with `DaprAppBuilder::workflows($registry)` so each work item runs as a request
to the web server. Set the same `APP_API_TOKEN` on the app, worker, and sidecar; dispatching without it is refused.

Before you change a deployed workflow, guard the change with `if ($ctx->isPatched('fraud-check')) { ... }`, or register
both implementations with `$registry->versionedWorkflow('Checkout', ['v1' => CheckoutV1::class, 'v2' => CheckoutV2::class])`.
Otherwise running instances fail with `NonDeterministicWorkflowException`. Do not combine the two in one workflow.

Test workflows with `Dapr\Testing\WorkflowTester`: `new WorkflowTester($registry)->fakeActivity('Charge', $closure)`, then
`->start('Checkout', $order)->raiseEvent('approved')->finish()->output()`. Timers do not wait.

In Symfony and Laravel, configure `workflows` and `activities` (name to invokable class) and run `dapr:workflows`
(with `--dispatch=URL` for dispatched execution).

Start and steer instances from any process whose sidecar has the app ID of the worker:

```php
$id = $client->workflow->schedule('Checkout', input: ['id' => 'order-1', 'lines' => []]); // also instanceId: 'order-1'
$client->workflow->raiseEvent($id, 'approved', ['by' => 'ada']);
$state = $client->workflow->waitForCompletion($id, timeoutSeconds: 60); // $state->getOutput()
$history = $client->workflow->getHistory($id); // rerun($id, $event->id) repeats from a scheduled step
```

## Errors

Client calls throw. Catch from specific to general:

- `Dapr\Exceptions\EtagConflict`: the stored ETag changed since it was read.
- `Dapr\Exceptions\ConnectionFailed`: connection failed before any bytes were sent (sidecar down or not ready).
- `Dapr\Exceptions\SidecarUnavailable`: no response arrived in time. After a write or `publish()`, the outcome is
  unknown: the event may still arrive, so do not compensate as if it definitely failed.
- `Dapr\Exceptions\DaprException`: the sidecar returned an error; inspect `getStatusCode()` and `getDaprErrorCode()`,
  such as `ERR_STATE_STORE_NOT_FOUND` for an unknown component name.

`retries:` retries only idempotent calls such as `state->get()` and `state->delete()`. It never retries `state->save()`,
`publish()`, `invoke()`, bindings, or actor calls. Never catch `\Throwable` around a client call inside `Concurrent`:
it swallows `TaskCancelled`.

## Test without Dapr

`Dapr\Testing\FakeSidecar` stores state in memory (with ETags and transactions) and records published events. Unhandled
calls require a stubbed response or throw a `LogicException` naming the request.

```php
use Dapr\PubSub\CloudEvent;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\FakeSidecar;
use GuzzleHttp\Psr7\Response;

$sidecar = new FakeSidecar()
    ->respondToInvoke('billing', 'total', ['amount' => 5])
    ->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x'])
    ->respond('POST', '/v1.0/publish/pubsub/audit', new SidecarUnavailable('down'))    // fail a publish
    ->respondOnce('POST', '/v1.0/state/statestore', new Response(409))                 // the next save: EtagConflict
    ->respond('POST', '/v1.0/actors/Counter/customer-7/method/increment', null);       // an actor call
$client = $sidecar->client(); // a real DaprClient

new Checkout($client)->placeOrder('book');
self::assertSame(['item' => 'book'], $sidecar->published('orders')[0]->data);
self::assertNotNull($client->state->get('statestore', 'order-1')->value);

// A handler is a plain object:
$event = new CloudEvent(id: '1', source: 'test', type: 'order', data: ['id' => 'order-1']);
self::assertSame(DeliveryStatus::Success, new OrderHandler()->handle(new TopicEvent('pubsub', 'orders', $event)));

// So is an actor, once it is connected to the fake sidecar:
$counter = new Counter('customer-7');
$counter->init($client->actor, new \Dapr\Actors\ActorReference('customer-7', 'Counter'));
$counter->increment(5);
self::assertSame(5, $counter->get());

// If it creates reminders or timers, set the answer:
$sidecar->respond('POST', '/v1.0/actors/Counter/customer-7/reminders/expire', null);
```

`$sidecar->requests` lists every call: `->method`, `->path`, `->query`, `->headers`, and `->json()` for the body. The state of
hosted actors is kept too: to test what an actor saves, send its calls to the `DaprAppHandler`, such as
`new ServerRequest('PUT', '/actors/Counter/customer-7/method/increment', body: '5')`.

To test routing, build the `DaprAppHandler` and call `handle(new ServerRequest('POST', '/dapr/pubsub/pubsub/orders', ...))`.

## Run it

```bash
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id orders --app-port 8080 --resources-path ./components -- \
    php -S 127.0.0.1:8080 public/index.php
```

A worker next to the web app uses the same sidecar. Give the sidecar fixed ports (`--dapr-http-port 3500 --dapr-grpc-port 50001`)
and start the worker with `DAPR_HTTP_PORT=3500 DAPR_GRPC_PORT=50001 php worker.php`.

For Symfony end with `php -S 127.0.0.1:8080 -t public public/index.php`, for Laravel with
`php artisan serve --port=8080 --no-reload`.

`dapr init` installs Redis `statestore` and `pubsub` components in `~/.dapr/components`, which are used without
`--resources-path`. Components without Redis for `./components`:

```yaml
apiVersion: dapr.io/v1alpha1
kind: Component
metadata: { name: statestore }
spec:
  type: state.in-memory
  version: v1
  metadata: [{ name: actorStateStore, value: "true" }] # actors and workflows need this
---
apiVersion: dapr.io/v1alpha1
kind: Component
metadata: { name: pubsub }
spec: { type: pubsub.in-memory, version: v1, metadata: [] }
```
 Note that `pubsub.in-memory` blocks `publish()` while the subscriber
handles the previous event, so do not benchmark with it.

**Provision enough PHP workers.** A request waiting on the sidecar while the sidecar calls back into the same app
(actors, self-invocation) consumes two workers simultaneously. You need more workers than the number of
requests and callbacks that can be waiting at the same time, or calls will time out under load (including under php-fpm). Leave `--app-max-concurrency` unset
unless needed: waiting callbacks count against it and a low limit can deadlock the app.

| Symptom | Cause |
| --- | --- |
| `ConnectionFailed` | not started with `dapr run`, or `DAPR_HTTP_PORT` does not reach PHP (php-fpm `clear_env`) |
| calls time out under load, but work one by one | every PHP worker waits for a callback: add workers. Or waiting callbacks use up `--app-max-concurrency`: raise it |
| events never arrive | no `--app-port`, wrong component or topic name; check `curl localhost:8080/dapr/subscribe` |
| an event goes to the dead-letter topic after one failure | no `Resiliency` retry policy |
| the same event arrives again and again | the handler throws or returns `DeliveryStatus::Retry`; read the app log |
| `ERR_ACTOR_...`, or an actor call that hangs | no `actorStateStore`, type not registered, or a single PHP worker |
| `404 ERR_ACTOR_NOT_FOUND` for one method | it is not on an interface marked `#[ActorInterface]` |

## Read more

These files come with the package, under `vendor/dapr/php-sdk/`. Read the one you need before you guess a signature;
`src/` is typed and documented too.

| File | For |
| --- | --- |
| `docs/getting-started.md` | a complete first app in plain PHP with a test |
| `docs/client.md` | client options, retries, exceptions, typed values |
| `docs/building-blocks.md` | every client call by building block |
| `docs/pubsub.md` | publishing, bulk, dead letters, raw payloads, routing rules |
| `docs/integration.md` | callbacks in plain PHP, tokens, all Symfony and Laravel options, Messenger, Lock and Cache adapters |
| `docs/actors.md` | timers, reminders, lifecycle, reentrancy, proxies |
| `docs/concurrency.md` | `Concurrent`, cancellation, Amp, ReactPHP and Swoole |
| `docs/workflows.md` | workflows, activities, workers, retries, versions, managing instances |
| `docs/testing.md` | `FakeSidecar`, `WorkflowTester`, tests of handlers and actors |
| `docs/workers.md` | long-running workers for workflows, events, actors and configuration |
| `UPGRADE-2.0.md` | moving from 1.x |
