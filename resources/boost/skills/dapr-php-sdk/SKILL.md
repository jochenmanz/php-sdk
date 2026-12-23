---
name: dapr-php-sdk
description: Build PHP apps on Dapr with the dapr/php-sdk package (2.x). Use when writing or changing PHP code that calls a Dapr sidecar (state, pub/sub, service invocation, secrets, bindings, configuration, locks, jobs, cryptography, conversation), receives Dapr callbacks (subscriptions, input bindings, jobs, invoked methods), hosts or calls virtual actors, writes, runs or manages Dapr workflows, or tests such code, in plain PHP, Symfony or Laravel.
license: Apache-2.0
---

# Building with the Dapr PHP SDK

A Dapr app is two processes: your PHP app and a **sidecar** (`daprd`) next to it. Traffic goes both ways, over HTTP:

- **Client calls**: PHP calls the sidecar through `Dapr\Client\DaprClient`.
- **Callbacks**: the sidecar calls PHP to deliver events, jobs, invocations and actor calls. `Dapr\AppCallback\DaprAppHandler`
  answers them. The app needs a web server and the sidecar needs its port (`--app-port`).

Requires PHP 8.5+ and Dapr 1.19+. This skill is for version 2.x: check `composer show dapr/php-sdk` first. Version 1.x
has another API (`Dapr\App`, php-di) and its code does not carry over. 2.0 has no release yet, so install it from its
repository:

```bash
composer config repositories.dapr-php-sdk vcs https://github.com/jochenmanz/php-sdk
composer require dapr/php-sdk:dev-main
```

## Choose the building block

| The app must... | Use | Direction |
| --- | --- | --- |
| store and read data by key | `$client->state` | call |
| tell other apps something happened | `$client->pubsub->publish()` | call |
| react to such events | a `TopicHandler` with `#[Subscription]` | callback |
| ask another app and wait for its answer | `$client->invoke` | call |
| answer other apps | `DaprAppBuilder::invocation()`, or `invocations` in the Symfony or Laravel configuration | callback |
| do something later or on a schedule | `$client->jobs->schedule()` and `DaprAppBuilder::job()` | both |
| keep state per entity and change it one call at a time | an actor | both |
| read secrets | `$client->secret` | call |
| send to or receive from an outside system (mail, queue, cron) | `$client->binding`, `DaprAppBuilder::binding()` | both |
| read settings that change at run time | `$client->configuration` | both |
| let only one process do something | `$client->lock` | call |
| carry a process of several steps through crashes and long waits | a workflow, served by a `WorkflowWorker` | worker |
| start, watch or steer a workflow | `$client->workflow` | call |
| talk to an LLM | `$client->conversation` | call |

**Not possible with this SDK:** streaming subscriptions (events arrive as callbacks), and the history, listing, rerun and
schedules of workflows. Say so instead of inventing an API.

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
YAML file. Look for the project's files before you choose names.

`as:` builds a class from the JSON through its constructor parameters and public properties: nested classes, backed
enums and `DateTimeImmutable` included. An `array` property stays decoded JSON. Scalars convert as in PHP (`"2"` becomes
2), so check what matters in the constructor and throw an `\InvalidArgumentException`.

Schedule work. The app's `job()` handler receives it:

```php
$client->jobs->schedule('nightly-report', schedule: '@daily', overwrite: true);
$client->jobs->schedule('remind-42', data: ['order' => 42], dueTime: '10m', overwrite: true); // once
```

Run calls at the same time, on one thread and without promises:

```php
use Dapr\Concurrency\Concurrent;

[$user, $cart] = Concurrent::all(
    fn() => $client->state->get('statestore', 'user'),
    fn() => $client->state->get('statestore', 'cart'),
);
```

Update a key other processes write too: send the ETag you read, and start over on a conflict.
First-write makes the save fail as well when the key was missing and someone else has created it since.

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
use Dapr\Exceptions\Http\MalformedPayload;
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
            return DeliveryStatus::DROP; // sending it again cannot repair it
        }

        // ... must be idempotent: Dapr delivers at least once. $event->event->id identifies the event.

        return DeliveryStatus::SUCCESS; // RETRY, or any exception, counts as failed: the event is delivered again
    }
}
```

`deadLetterTopic: 'orders-dead'` keeps failed events, but on its own it allows **one attempt only**. Add a Dapr
`Resiliency` policy when events should be retried first (`docs/pubsub.md` has one).

**Plain PHP** serves everything from one front controller, `public/index.php`:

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
    ->service(DaprClient::class, $client) // for constructors of handler and actor classes; register every one they need
    ->subscriber(OrderHandler::class)
    ->invocation('orders', static function (InvocationEvent $call) use ($client): mixed {
        $order = $call->dataAs(Order::class); // or $call->data; a body that does not fit answers 400 by itself
        $client->state->save('statestore', new StateItem($order->id, $order));

        return $order; // sent as JSON; null answers an empty 200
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

`invocation()`, `job()` and `binding()` take a closure, an object or a class name (`InvocationHandler`, `JobHandler`,
`InputBindingHandler`), so larger handlers get their own class. Your own routes go into a PSR-15 handler passed to `->fallback()`. Pass a PSR-3
logger, such as Monolog, to `->logger()`: without one, a handler's exception is only visible as a `500`.

**Symfony:** register `Dapr\Bridge\Symfony\DaprBundle` in `config/bundles.php` and import its routes in
`config/routes/dapr.php` with `$routes->import('.', 'dapr')`. An autoconfigured service with `#[Subscription]` is
subscribed without further configuration. Actors, jobs, bindings and invoked methods
(`invocations`) are listed in `config/packages/dapr.yaml`. Inject
`Dapr\Client\DaprClient`.

**Laravel:** add `Dapr\Bridge\Laravel\DaprServiceProvider::class` to `bootstrap/providers.php` and run
`php artisan vendor:publish --tag=dapr-config`. List handler classes in `config/dapr.php`:
`'subscriptions' => [App\Dapr\OrderHandler::class]`; actors, jobs, bindings and invoked methods (`invocations`)
have their own keys. Type-hint
`Dapr\Client\DaprClient`.

In both frameworks keep Dapr's callback routes outside user authentication and CSRF checks, and set `APP_API_TOKEN` to
protect them. Serve methods for other apps through `invocations`, not through ordinary routes, which do not check it.

## Actors

One actor instance per ID, one call at a time, with its own persistent state. The state store needs the metadata
`actorStateStore: "true"`.

```php
use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorProxy;
use Dapr\Actors\ActorState;
use Dapr\Actors\Attributes\ActorInterface;

#[ActorInterface] // required: only methods of a marked interface can be called
interface ICounter
{
    public function increment(int $amount): void; // at most one parameter

    public function get(): int;
}

class CounterState extends ActorState
{
    public int $count = 0; // public, with a default
}

class Counter extends AbstractActor implements ICounter
{
    public function __construct(string $id, private CounterState $state)
    {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return 'Counter';
    }

    #[\Override]
    public function increment(int $amount): void
    {
        $this->state->count += $amount; // saved when the call returns, rolled back when it throws
    }

    #[\Override]
    public function get(): int
    {
        return $this->state->count;
    }
}

$counter = new ActorProxy($client->actor)->get(ICounter::class, 'customer-7', 'Counter');
$counter->increment(5);
```

Assign whole values: `$this->state->items[] = $item` saves nothing. Write
`$this->state->items = [...$this->state->items, $item]`.

An actor is loaded for each call and leaves memory afterwards, so `onActivation()` runs before every call. Do not create
timers there: registering one again starts it over.

## Workflows

A workflow is a generator that yields what it waits for. Dapr replays it from the start after every step, so it must do the
same on each replay: no clock, no random numbers, no I/O. Use `$ctx->getCurrentDateTime()` and `$ctx->getRandomId()`, and put
everything else into activities. An activity may run more than once, so make it idempotent with
`$ctx->getTaskExecutionId()`.

```php
use Dapr\Workflow\Runtime\ActivityContext;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\RetryPolicy;
use Dapr\Workflow\Runtime\TaskFailedException;
use Dapr\Workflow\Runtime\WorkflowContext;
use Dapr\Workflow\Runtime\WorkflowWorker;

$registry = new Registry()
    ->workflow('Checkout', static function (WorkflowContext $ctx, array $order): \Generator {
        $receipt = yield $ctx->callActivity('Charge', $order, new RetryPolicy(maxAttempts: 3, firstRetryInterval: 2));
        try {
            yield $ctx->whenAll(array_map(static fn(array $line) => $ctx->callActivity('Pack', $line), $order['lines']));
        } catch (TaskFailedException) {
            yield $ctx->callActivity('Refund', $receipt);

            return 'refunded';
        }
        $approval = yield $ctx->waitForExternalEvent('approved', timeoutSeconds: 3600);

        return ['receipt' => $receipt, 'approval' => $approval];
    })
    ->activity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1')
    ->activity('Pack', PackLine::class)     // an invokable class
    ->activity('Refund', RefundOrder::class);

WorkflowWorker::inProcess($registry)->run(); // a long-running process: dapr run --app-id shop -- php worker.php
```

Activities that block or compute hold up `inProcess()`. Then use
`WorkflowWorker::dispatchingTo('http://127.0.0.1:8080')`, and register the same workflows in the app with
`DaprAppBuilder::workflows($registry)`: each work item becomes a request to the web server. Set the same `APP_API_TOKEN` for
the app, the worker and the sidecar; without it this is refused.

In Symfony and Laravel configure `workflows` and `activities` (name to invokable class) and run the `dapr:workflows`
command, with `--dispatch=URL` for the second form.

Start and steer instances from anywhere:

```php
$id = $client->workflow->scheduleNewWorkflow('Checkout', input: ['lines' => []]);
$client->workflow->raiseEvent($id, 'approved', ['by' => 'ada']);
$state = $client->workflow->waitForWorkflowCompletion($id, timeoutSeconds: 60); // $state->getOutput()
```

## Errors

Client calls throw. Catch from specific to general:

- `Dapr\Exceptions\EtagConflict`: the value changed since you read it.
- `Dapr\Exceptions\ConnectionFailed`: no connection, so nothing was sent. The sidecar is down or not ready.
- `Dapr\Exceptions\SidecarUnavailable`: no answer in time. After a write or `publish()` the outcome is unknown: the
  event may still arrive, so do not undo earlier steps as if it had failed.
- `Dapr\Exceptions\DaprException`: the sidecar refused; see `getStatusCode()` and `getDaprErrorCode()`, such as
  `ERR_STATE_STORE_NOT_FOUND` for a wrong component name.

`retries:` repeats only calls that are safe to repeat, such as `state->get()` and `state->delete()`. It never repeats
`state->save()`, `publish()`, `invoke()`, bindings or actor calls: decide for each whether your code may. Do not catch `\Throwable` around a client call inside `Concurrent`: it swallows
cancellation.

## Test without Dapr

`Dapr\Testing\FakeSidecar` keeps state in memory (with ETags and transactions) and records published events. Any other
call needs an answer first, or it throws a `LogicException` that names it.

```php
use Dapr\PubSub\CloudEvent;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Testing\FakeSidecar;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;

$sidecar = new FakeSidecar()
    ->respondToInvoke('billing', 'total', ['amount' => 5])
    ->respond('GET', '/v1.0/secrets/vault/db', ['password' => 'x'])
    ->respond('POST', '/v1.0/publish/pubsub/audit', new SidecarUnavailable('down'))    // fail a publish
    ->respondOnce('POST', '/v1.0/state/statestore', new Response(409))                 // the next save: EtagConflict
    ->respond('POST', '/v1.0/actors/Counter/customer-7/method/increment', null);       // an actor call: GET without
                                                                                       // a parameter, POST with one
$client = $sidecar->client(); // a real DaprClient

new Checkout($client)->placeOrder('book');
self::assertSame(['item' => 'book'], $sidecar->published('orders')[0]->data);
self::assertNotNull($client->state->get('statestore', 'order-1')->value);

// A handler is a plain object:
$event = CloudEvent::fromArray([
    'specversion' => '1.0', 'id' => '1', 'source' => 'test', 'type' => 'order', 'data' => ['id' => 'order-1'],
]);
self::assertSame(DeliveryStatus::SUCCESS, new OrderHandler()->handle(new TopicEvent('pubsub', 'orders', $event)));

// So is an actor; its state is plain memory here:
$counter = new Counter('customer-7', new CounterState($client->actor, new NullLogger()));
$counter->increment(5);
self::assertSame(5, $counter->get());
```

To test routing, build the `DaprAppHandler` and call `handle(new ServerRequest('POST', '/dapr/pubsub/pubsub/orders', ...))`.

## Run it

```bash
PHP_CLI_SERVER_WORKERS=16 dapr run --app-id orders --app-port 8080 --resources-path ./components -- \
    php -S 127.0.0.1:8080 public/index.php
```

For Symfony end with `php -S 127.0.0.1:8080 -t public public/index.php`, for Laravel with
`php artisan serve --port=8080 --no-reload`.

`dapr init` sets up Dapr, with a Redis `statestore` and `pubsub` in `~/.dapr/components`. For a throwaway setup use
`state.in-memory` and `pubsub.in-memory` components. The latter makes a publish wait while the topic's subscriber still
handles the previous event, so do not judge load behavior by it.

**Have enough PHP workers.** A request that waits for the sidecar while the sidecar calls back into the same app (actors,
self-invocation) holds one worker and needs another. You need more workers than requests and callbacks that wait like this
at the same time. With too few, calls time out under load. This applies to php-fpm too. Leave `--app-max-concurrency`
unset unless you need it: waiting callbacks count against that limit, so a low one stalls the app.

| Symptom | Cause |
| --- | --- |
| `ConnectionFailed` | not started with `dapr run`, or `DAPR_HTTP_PORT` does not reach PHP (php-fpm `clear_env`) |
| calls time out under load, but work one by one | every PHP worker waits for a callback: add workers. Or waiting callbacks use up `--app-max-concurrency`: raise it |
| events never arrive | no `--app-port`, wrong component or topic name; check `curl localhost:8080/dapr/subscribe` |
| an event goes to the dead-letter topic after one failure | no `Resiliency` retry policy |
| the same event arrives again and again | the handler throws or returns `RETRY`; read the app log |
| `ERR_ACTOR_...`, or an actor call that hangs | no `actorStateStore`, type not registered, or a single PHP worker |
| `404 ERR_ACTOR_NOT_FOUND` for one method | it is not on an interface marked `#[ActorInterface]` |

## Read more

These files come with the package, under `vendor/dapr/php-sdk/`. Read the one you need before you guess a signature;
`src/` is typed and documented too.

| File | For |
| --- | --- |
| `docs/client.md` | client options, retries, exceptions, serialization, tests |
| `docs/building-blocks.md` | every client call by building block |
| `docs/pubsub.md` | publishing, bulk, dead letters, raw payloads, routing rules |
| `docs/hosting.md` | callbacks in plain PHP, all Symfony and Laravel options, Messenger, Lock and Cache adapters |
| `docs/actors.md` | timers, reminders, lifecycle, reentrancy, proxies |
| `docs/concurrency.md` | `Concurrent`, cancellation, Amp, ReactPHP and Swoole |
| `docs/workflows.md` | workflows, activities, workers, retries, determinism, managing instances |
| `docs/deployment.md` | web servers, `dapr.yaml`, Kubernetes, tokens, health |
| `UPGRADE-2.0.md` | moving from 1.x |
