# Using this library

[![PHP Composer](https://github.com/dapr/php-sdk/actions/workflows/php.yml/badge.svg)](https://github.com/dapr/php-sdk/actions/workflows/php.yml)

This library is licensed with the MIT license.

Add the library to your `composer.json`:

> composer require dapr/php-sdk

The package only requires Guzzle and the PSR interfaces it uses. Integrations are optional and
installed on demand:

- Workflow runtime: `ext-grpc`, `grpc/grpc` and `google/protobuf`. `WorkflowRuntime::start()` fails with a
  message naming whatever is missing.
- `Dapr\Bridge\PhpDi`: `php-di/php-di`. `Dapr\Bridge\Psr11`: any PSR-11 container.
- `Dapr\Bridge\Symfony` and `Dapr\Bridge\Laravel`: the Symfony or Laravel components you already use.

Some basic documentation is below, more documentation can be
found [in the docs](https://docs.dapr.io/developing-applications/sdks/php/);

# Migrating to 1.2

In preparation for gRPC support in this SDK, there's now a new DaprClient in `\Dapr\Client\DaprClient`. Please update
your code to use the new client.

There shouldn't be many changes to your code to upgrade to 1.2+ from a prior version. Namely, there are some
deprecations:

### State manager method and parameter names (current API)

The state-management API now uses camelCase method and parameter names. Calls using
`save_state`, `get_state`, `delete_keys`, `save_object`, or `load_object` must be
updated to `saveState`, `getState`, `deleteKeys`, `saveObject`, or `loadObject`.
Named arguments such as `store_name:` must likewise be changed to `storeName:`.
Custom implementations of `IManageState` must update their method declarations
to the current interface. This is a source-compatibility break.

## Deprecations

The following have been deprecated and will be removed in 1.4+.

### \Dapr\SecretManager has been deprecated

Simply use the new client instead.

### \Dapr\Client has been deprecated

Simply use the new client: `\Dapr\Client\DaprClient`.

### \Dapr\PubSub\Publish has been deprecated

Simply instantiate `\Dapr\PubSub\Topic` directly or use the new client directly.

## Fallbacks and Upgrades

### \Dapr\State\StateManager

This class has been upgraded to use the new client. It shouldn't require any changes to your code, however, the old
behavior can be utilized with `\Dapr\State\StateManagerOld`.

### \Dapr\State\TransactionalState

This class has been upgrade to use the new client. It shouldn't require any changes to your code, however, the old
behavior can be utilized with `\Dapr\State\TransactionalStateOld`.

# Upgrading

Hosting the sidecar's callbacks moved into the library (see [Hosting the app callbacks](#hosting-the-app-callbacks)).
This is a modernization branch, so the old app-hosting surface was removed without deprecation shims. Everything else,
including the `Subscription` positional constructor, stays source-compatible.

## Removed

| Removed | Replacement |
| --- | --- |
| `Dapr\Examples\App` (`$app->get()`, `post()`, `any()`, `start()`, `process()`, `run()`), including the php-di/Invoker parameter injection into route callbacks | `Dapr\AppCallback\DaprAppBuilder` and `DaprAppHandler`. Your own routes go into a `RequestHandlerInterface` passed to `fallback()`; it receives a PSR-7 request and returns a PSR-7 response. |
| `Dapr\Examples\SapiEmitter` | `Dapr\AppCallback\SapiEmitter` |
| `Dapr\Examples\InvokerParameterResolver` | None. A fallback handler takes the request and builds the response itself. |
| `Dapr\Routes\ActorRouteHandler`, `ConfigRouteHandler`, `HealthRouteHandler`, `SubscriptionRouteHandler`, and their registrations in the Symfony bundle (`services.php`) and `DaprServiceProvider` | `DaprAppHandler` serves these routes. Drop any service definition or binding that names them. |
| `Dapr\PubSub\Subscriptions` (and its Symfony service and Laravel singleton) | `AppCallbacks` serialises the discovery document. Register subscriptions with `DaprAppBuilder::topic()`, or declare a `PubSubConfiguration`'s subscriptions without handlers with `pubSubConfiguration()`. |
| The `App`, route handler, `RouteCollector` and `Subscriptions` definitions in `examples/config.php`, and the `Dapr\Examples\` autoload mapping | The file still builds the outbound client and handlers with php-di. Build `DaprAppBuilder` directly instead of resolving `App`. |
| `nikic/fast-route`, `php-di/invoker` (as a direct dependency) and `psr/http-server-middleware` in `require-dev` and in `examples/*/composer.json` | None needed. `php-di/invoker` stays installed as a dependency of `php-di/php-di`. |

## Changed behaviour

- Actor callbacks answer exactly `200` on success. Deactivate answered `204` before. An unknown actor type, unknown
  method or unresolvable actor answers `404` instead of `500`.
- An unhealthy `HealthCheck` answers `503` on `GET /healthz`. It answered `500` before.
- Route matching: literal route segments match percent-decoded on both sides, so `/t/a%3Ab` and `/t/a:b` are one
  route. Registering both is a collision and throws `InvalidArgumentException` when the handler is built. An app that
  registered two routes differing only in that spelling must drop one. Placeholder segments are still decoded exactly
  once.
- Symfony and Laravel configuration: `reentrant_config` becomes `reentrancy` (`{enabled, max_stack_depth}`), the
  `actors_config` durations become `DateInterval`s (integer seconds or an ISO 8601 duration string), and `handler`
  keys are added to subscriptions, bindings and jobs. The Symfony bundle also honours `actors[].type`, which it used
  to drop; omitted, it is the short class name (see [Symfony](#symfony)). `DaprBundle` extends `Bundle` instead of
  `AbstractBundle`, which never loaded the bundle's `DaprExtension`; a kernel that registers the bundle now gets the
  Dapr services. Import the routes with `$routes->import('.', 'dapr')` to host actors, subscriptions, bindings and
  jobs.
- Laravel (see [Laravel](#laravel)):
  - `DaprServiceProvider` registers the Dapr routes on boot, outside the `web` group. If your app already routes
    `/dapr/config`, `/healthz`, `/actors/...`, `/job/...` or a binding path itself, remove those routes or set
    `dapr.routes.enabled` to `false`.
  - `dapr.actors` is a list of `['class' => ..., 'type' => ...]` entries, as it was documented, and the type defaults
    to the short class name. The type => class map that `ActorConfig` took unchanged is no longer accepted and fails
    with a message that names the entry; write `['class' => Counter::class, 'type' => 'Foo']` instead of
    `'Foo' => Counter::class`.
  - A subscription without a `route` is delivered to `/dapr/pubsub/{pubsub_name}/{topic}`. The route defaulted to the
    topic name before.
  - `actors_config.reentrant_config` fails with a message that names `reentrancy`. A published config that still has
    `'reentrant_config' => null` keeps working.
- Workflows: replay mismatch detection. The executor records the kind of every scheduled history event (activity,
  child workflow or timer) and the activity or child-workflow name. When orchestrator code allocates a sequence ID
  that history already holds as another kind or name, it throws
  `Dapr\Workflow\Runtime\NonDeterministicWorkflowException` and the orchestration fails. In-flight instances whose
  code changed incompatibly, such as a renamed activity or a timer added before an existing call, now fail instead
  of continuing with wrong results. Finish or terminate such instances before deploying the change, or version the
  workflow.
- Workflows: scheduling methods return `Task` (see [Workflows](#workflows)).
  - `WorkflowContext::callActivity()`, `callChildWorkflow()`, `createTimer()` and `waitForExternalEvent()` declare
    `Task` as their return type instead of `mixed`. Workflow code is unaffected. A subclass of `WorkflowContext` that
    overrides one of them with a `mixed` return type no longer compiles.
  - A resolved `Task` remembers its outcome. Yielding it again returns the same value, or throws the same exception
    instance, and consumes no second external event. `Task::getResult()` returns the value or throws the task's
    exception, and throws `LogicException` before the task has resolved. It returned `null` before.
  - `Task::fail()` takes optional trailing arguments (the exception and the resolution). Calls with the old two
    arguments keep working.
  - A failed activity or child workflow throws `TaskFailedException`, a subclass of `\RuntimeException` with the same
    message, so existing `catch (\RuntimeException)` blocks still match.
  - An external event that reached history before a timed `waitForExternalEvent` skips the timeout timer. The decision
    now compares the event's history position with what history recorded at the wait's sequence ID, so replay
    allocates the same sequence IDs as the first run. Before, the wait allocated a timer on replay when a later task
    already held the next ID. That is the `NonDeterministicWorkflowException` described above, or, before that
    detection existed, a duplicated task.
- Workflows: activities carry a task execution ID (see [Task execution ID](#task-execution-id)).
  - The `scheduleTask` action gains a `taskExecutionId` key, which the worker sends as
    `ScheduleTaskAction.taskExecutionId`. The sidecar delivered an empty string before. This is the only change to the
    actions an orchestrator emits.
  - `ActivityContext` gains a trailing optional constructor argument `string $taskExecutionId = ''` and
    `getTaskExecutionId()`. `OrchestrationExecutor` gains a trailing optional `string $executionId = ''`. Existing
    constructions keep working.
  - `TaskHubGrpcWorker` has a new protected `sendActivityResponse()`. A subclass that declares a method of that name
    must match its signature.
- Workflows: activity retry policies (see [Retry policies](#retry-policies)).
  - `WorkflowContext::callActivity()` and `OrchestrationExecutor::scheduleTask()` gain a trailing optional
    `?RetryPolicy $retryPolicy = null`. Without a policy the emitted actions are unchanged. A subclass of
    `WorkflowContext` that overrides `callActivity()` must accept the new parameter.
  - A retrying call emits a new action type `createRetryTimer` (name `<activity>-retry`, `fireAt`, `origin`
    `activityRetry`, `taskExecutionId`), which the worker sends as a `CreateTimerAction` with `name` and the
    `activityRetry` origin. Plain timers and event timeouts keep their origins and have no name. Code that consumes
    `OrchestrationResult::$actions` directly must handle the new type.
  - A retry takes two sequence IDs. Adding a policy to a call whose attempt already failed in an in-flight instance
    makes the retry claim IDs that history holds for later calls, which fails with `NonDeterministicWorkflowException`.
    Treat it like any other change to the call order (see the determinism rules).
  - The worker reports `TaskFailureDetails.isNonRetriable = true` when an activity or an orchestrator throws a
    `NonRetriableException`. The flag was never set before.
- Workflows: child-workflow retry policies and generated child instance IDs (see
  [Retrying child workflows](#retrying-child-workflows)).
  - `WorkflowContext::callChildWorkflow()` and `OrchestrationExecutor::scheduleChildWorkflow()` gain a trailing optional
    `?RetryPolicy $retryPolicy = null`. Without a policy the emitted actions are unchanged, apart from the generated
    instance ID described below. A subclass of `WorkflowContext` that overrides `callChildWorkflow()` must accept the
    new parameter. Attempts 2 and later emit the `createChildWorkflow` action with an extra `retryParentInstanceId`
    key, which the worker sends as `retryParentInstanceInfo`. A retry timer for a child has `origin`
    `childWorkflowRetry` and an `instanceId` key.
  - Generated child instance IDs (no explicit `$instanceId`) now include the parent's execution ID. A continue-as-new
    generation restarts the sequence IDs under the same instance ID, so the old ID let a later generation's children
    reuse the IDs of an earlier generation's. New calls get different IDs than before. A child that history already
    holds keeps its ID, and a replay never emits the ID again, so in-flight instances are not affected. Code that
    predicted a generated ID outside the workflow must use the new rule. When the sidecar sends no execution ID, the
    old derivation stays and generations are not told apart.
- Audit fixes (state, actors, workflows, clients):
  - `StateManager::saveState()` (with an ETag), `saveObject()` and `deleteKeys()` throw `Dapr\exceptions\SaveStateFailure`
    or `Dapr\exceptions\DeleteStateFailure` when the sidecar rejects the write, such as an ETag mismatch. They returned
    silently before. `saveObject()` uses the `$consistency` argument when given and the `StateStore` attribute's
    otherwise; it ignored the argument before.
  - `TransactionalState::begin(prefix: ...)` now commits under the prefixed storage keys. It read with the prefix and
    wrote without it before. ETags are still looked up by property name.
  - `ActorHandler` percent-encodes the actor type, actor ID, method, state key, reminder name and timer name, each as
    one path segment. A reserved character such as `/` or `?` in one of them no longer changes the endpoint.
  - `TaskHubGrpcWorker::stop()` only requests the stop. The worker ends after the work item in progress and closes its
    channel when `start()` returns; `stop()` used to wait up to 30 seconds, which stalled when it was called from
    inside a workflow or activity. The `MAX_CONCURRENT_WORK_ITEMS` and `MAX_QUEUE_SIZE` queue is gone: work items
    always ran one at a time.
  - `Registry::addOrchestrator()` and `addActivity()` no longer name a closure after its first parameter's type, which
    gave every workflow that takes a `WorkflowContext` the same name. Register closures with `addNamedOrchestrator()`
    or `addNamedActivity()`. Array callables still register as `Class.method`.
  - `WorkflowRuntime` serves once. `isRunning()` is true only while `start()` runs and is false again after it
    returns or throws (it stayed true before). `stop()` now only requests the stop; it no longer clears the flag
    itself. A second `start()` on a runtime that has run throws, because the worker stays stopped and the registry stays
    closed to registrations; it used to return at once without serving. `WorkflowRuntime::__construct()` takes an
    optional `?TaskHubGrpcWorker $worker`.
  - History events are typed. `HistoryEventMapper::map()` returns a `Dapr\Workflow\Runtime\History\HistoryEvent`
    (a timestamp and one of the variants in `Runtime\History`) instead of an array with a `type` key, and the worker's
    protected `convertHistoryEvent()` seam is gone. `OrchestrationExecutor::execute()` accepts `HistoryEvent` objects
    and the old arrays alike; an array lacking a field its type needs (`taskId`, `eventName`) now throws
    `\InvalidArgumentException` before the orchestrator runs, instead of failing later in the replay. A `taskId` must
    be a PHP integer; numeric strings also throw `\InvalidArgumentException`. An event of an
    unknown type still only takes its place in the history order. `OrchestrationExecutor` keeps its replay state in
    one `ReplayState` that every `execute()` call replaces, so the custom status of an earlier call no longer shows in
    the next one on the same executor.
  - The worker decides a work item's outcome first and sends the completion once. A completion RPC that fails
    (a lost connection) used to be answered with a second completion that reported the workflow or activity as failed
    although it had succeeded. The failed send now escapes to the reconnect loop and the sidecar redelivers the item.
  - Workflow actions are typed. `OrchestrationResult::$actions` holds `Dapr\Workflow\Runtime\Action\OrchestrationAction`
    objects keyed by sequence ID instead of arrays with a `type` key (`ScheduleTask`, `CreateChildWorkflow`,
    `CreateTimer`, `CreateEventTimeout`, `CreateActivityRetryTimer`, `CreateChildWorkflowRetryTimer`,
    `CompleteOrchestration`, `TerminateOrchestration`, `FailOrchestration`, `ContinueAsNew`). Timer deadlines are
    `DateTimeImmutable`s. `OrchestrationExecutor::getPendingActions()` and `clearPendingActions()` are removed. The
    messages sent to the sidecar are unchanged. Where the sections above name an action `type` or key, read the
    matching class and property.
  - `DaprHttpClient::sidecar($httpPort)` builds the sidecar client and `HttpMiddlewareConfiguration::defaults()` the
    default middleware stack; `DaprAppBuilder`, the Laravel provider, the Symfony bundle and `examples/config.php` use
    them. `examples/config.php` no longer defines `dapr.http.middleware.request` and `dapr.http.middleware.response`.
    The Symfony bundle used to build `http://localhost:` with no port when `DAPR_HTTP_PORT` was unset; it now uses `3500`.
- Lifecycles that were implicit are explicit states (state fixes):
  - `TransactionalState::begin()` on a state that is already open or committed reloads every key and starts a new
    transaction. It used to record a delete for every loaded key, so an empty `commit()` after a second `begin()` wiped
    the data. Operations still pending at that second `begin()` are discarded with a warning. `begin()` throws
    `Dapr\exceptions\TransactionNotBegun` when a property was assigned before the first `begin()`: such a write is plain
    memory and was never persisted. This includes a value a subclass constructor assigns, such as
    `$this->complex = new Obj()`: declare a default on the property instead (a value that needs `new` cannot be one),
    or assign it after `begin()`. A `begin()` whose load failed halfway leaves the properties as they were, so it can
    be retried. A property without a declared default that the store does not hold stays unset after `begin()`, and
    writing it is recorded like any other write; `begin()` used to fail with a PHP `Error` for it. `StateAlreadyCommitted` extends the new `Dapr\exceptions\IllegalStateTransition` (a `LogicException`,
    so it is still an `Exception`).
  - `DaprLockStore::exists()` returns whether the Key holds the lock (and has not expired) instead of throwing.
    Releasing through Symfony's `Lock` unlocked and then threw `LockAcquiringException` before; so did its destructor.
  - `TaskHubGrpcWorker` gives up after five connection failures in a row, but a connection that stayed up for 60 seconds
    (`stableConnectionMs()`) before it failed starts a new count. The count used to reset only when a stream ended
    cleanly, so a worker died at its fifth dropped stream however long it served in between.
  - A `TaskHubGrpcWorker` can serve again after `start()` returns; the stop flag used to stay set for good, so a worker
    handed to a second `WorkflowRuntime` served nothing and still used that runtime up. `start()` on a worker that is
    already serving throws `IllegalStateTransition`. `stop()` on an idle worker cancels the next `start()` once, without
    connecting or closing the registry; it used to make `start()` return at once after closing the registry. The new
    protected seams `isStopRequested()`, `monotonicMs()` and `stableConnectionMs()` can collide with a method of the same
    name in a subclass. `WorkflowRuntime` still serves once.
  - Deactivating an actor no longer brings its file cache back. The deactivate callback is a turn, and the turn's commit
    flushed the in-memory cache over the directory `deactivateActor()` had just deleted, so the next activation could
    read state another host had since changed. The cache is now cleared after the turn committed. `onDeactivation()`
    runs before the clearing instead of after it, and its writes are still committed. A turn that fails after
    requesting the deactivation still clears the cache, and so does an `onDeactivation()` that throws. Turns on one
    activation can nest (a reentrant call); only the outermost commits. A nested turn that fails rolls back the whole
    activation, including what the enclosing turn wrote before it. An enclosing turn that catches the failure and
    carries on commits only what it writes afterwards, with the same instance: the activation is dropped when that
    enclosing turn ends, so no second instance appears meanwhile.
  - A `Task` keeps the first outcome it was resolved with. `complete()` and `fail()` on a resolved task throw
    `IllegalStateTransition`; a failed task used to accept a later `complete()` and silently lose the value. A
    `RetryingTask` also refuses moves it cannot make: a timer while it is resolved, a resolution while its retry timer
    runs. The executor never made these moves, so only code that drives the handles by hand is affected.
  - A task's kind is `Dapr\Workflow\Runtime\TaskKind` (`$task->kind`); `$task->type` stays the same string, so code
    that reads it is unaffected. `new Task()` and `CompositeTask::__construct()` take either, and a string that names no
    kind throws `\ValueError`.
    `waitForExternalEvent()` still declares `Task` but returns an `EventWaitTask`, whose `timeoutTaskId` is null for a
    wait without a timeout. A `RetryingTask` of any kind but an activity or child workflow throws `\InvalidArgumentException`.
  - An orchestration is `Active`, `Suspended` or `Terminated` (`ReplayState::$phase`), never two of those. A termination
    that arrives while suspended used to leave both flags set. Termination ends the orchestration: a later suspend or
    resume is ignored and events buffered during the suspension are dropped. `execute()` returns the same actions for
    every history as before.
  - `StateManager::saveObject()` fails with `Dapr\exceptions\StaleObjectEtags` (a `SaveStateFailure`) before any request
    when an object is saved a second time with first-write consistency without being loaded again: the first save spent
    the ETags it loaded and Dapr returns no new ones, so the store used to reject the second save as a concurrent
    modification. Load the object again to save it again. Last-write saves, and a failed save, are unchanged.
  - `ActorState::init()` throws `IllegalStateTransition` when a property was assigned before it (that write is plain
    memory and `init()` used to discard it silently) or when the state is already initialized (a second `init()` recorded
    a delete for every key). Reading or writing an undeclared key, or saving, before `init()` throws the same
    exception instead of a PHP `Error`. The runtime calls `init()` while it activates an actor, so a state class that
    assigns a property in its constructor (declare a default on the property instead) makes every call to that actor
    type answer `404 ERR_ACTOR_NOT_FOUND` ("Actor could not be located"); the cause is in the critical log line.

# Creating a Dapr Client

```php
$builder = new \DI\ContainerBuilder();
$builder->addDefinitions('vendor/dapr/php-sdk/examples/config.php');
$client = $builder->build()->get(\Dapr\Client\DaprClient::class);
```

## Sidecar Shutdown Lifecycle

Prefer host-managed shutdown wiring instead of deferred internal scheduling.

```php
$shutdown = $client->createShutdownHandler();

// host decides when to execute
$shutdown();
```

# Hosting the app callbacks

The Dapr sidecar calls your app for actor invocations, actor config, health, pub/sub discovery and delivery, input
bindings and scheduled jobs. `Dapr\AppCallback\DaprAppHandler` answers all of them. It is a PSR-15
`RequestHandlerInterface`, so any host that can turn its request into a PSR-7 `ServerRequestInterface` can mount it.
It needs no container, router or framework.

`DaprAppBuilder` builds a working handler with defaults for everything. The plain-PHP host below is
[`examples/frameworkless/index.php`](examples/frameworkless/index.php). Run it from the repository root with
`php -S 127.0.0.1:8080 examples/frameworkless/index.php`.

```php
<?php

require_once __DIR__ . '/vendor/autoload.php';

use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

$onOrder = static function (TopicEvent $event): DeliveryStatus {
    error_log("order {$event->event->id}: " . json_encode($event->event->data));

    return DeliveryStatus::SUCCESS;
};

// Your own routes: everything the Dapr handler does not own lands here.
$app = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return match ($request->getMethod() . ' ' . $request->getUri()->getPath()) {
            'GET /' => new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            default => new Response(404, ['Content-Type' => 'application/json'], '{"errorCode":"ERR_NOT_FOUND"}'),
        };
    }
};

$handler = new DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->topic(new Subscription('pubsub', 'orders'), $onOrder)
    ->topic(new Subscription('pubsub', 'orders-bulk', bulkSubscribe: new BulkSubscribe(true, 10, 500)), $onOrder)
    ->binding('cron', static function (BindingEvent $event): void {
        error_log('cron fired');
    })
    ->job('nightly-report', static function (JobEvent $job): void {
        error_log("job {$job->name}: {$job->body}");
    })
    ->fallback($app)
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
```

What the handler serves:

| Callback | Route |
| --- | --- |
| Actor config, health | `GET /dapr/config`, `GET /healthz` |
| Actor method, timer, reminder, deactivate | `PUT /actors/{type}/{id}/method/{method}`, `…/method/timer/{name}`, `…/method/remind/{name}`, `DELETE /actors/{type}/{id}` |
| Subscription discovery | `GET /dapr/subscribe` |
| Topic delivery, single and bulk | `POST` to the subscription's route (default `/dapr/pubsub/{pubsub}/{topic}`) |
| Input binding probe and event | `OPTIONS` and `POST /{binding}` (or the `route` you pass to `binding()`) |
| Jobs | `POST /job/{name}`; `anyJob()` handles names without a handler of their own |

Topic, binding and job handlers are closures or `TopicHandler`, `InputBindingHandler` and `JobHandler` objects. A
string registers a class name that the `HandlerResolver` builds on first use (the default resolver uses the
`ObjectFactory`). Pass `null` as the topic handler to declare a subscription that your fallback or framework serves.

Matching is exact: the query string is ignored, there is no trailing-slash normalisation, and literal routes win over
templated ones. A path parameter is percent-decoded once. A literal segment matches when it is equal after
percent-decoding on both sides. A request for a path that matches but uses the wrong method goes to the fallback, or
answers `405` with an `Allow` header when there is none. `$handler->routes()` returns the route table, which host
bridges use to register the same routes.

The handler also applies `APP_API_TOKEN` checking, tracing header propagation and actor reentrancy tokens to every
request, including the fallback's. A handler instance is reusable across requests, so mount one per worker.

## Symfony

`Dapr\Bridge\Symfony\DaprBundle` builds the same handler from configuration and serves it through your routes. Install
`symfony/routing` and `symfony/http-foundation` next to the components the bundle already needs.

```php
// config/bundles.php
return [Dapr\Bridge\Symfony\DaprBundle::class => ['all' => true]];
```

```yaml
# config/packages/dapr.yaml
dapr:
  actors:
    - { class: App\Actor\Counter }                      # the Dapr type defaults to the short class name: "Counter"
    - { class: App\Actor\Cart, type: ShoppingCart }
  actors_config:
    idle_timeout: 3600           # integer seconds or an ISO 8601 duration; months and years are rejected
    scan_interval: PT30S
    drain_timeout: PT1M
    drain_enabled: true
    reminders_storage_partitions: 3
    reentrancy: { enabled: true, max_stack_depth: 8 }
  subscriptions:
    - pubsub_name: pubsub
      topic: orders
      handler: App\Handler\OrderHandler                 # a service ID; omit it to only declare the subscription
      route: /orders                                    # defaults to /dapr/pubsub/{pubsub_name}/{topic}
      metadata: { rawPayload: true }
      dead_letter_topic: orders-dead
      bulk: { enabled: true, max_messages_count: 10, max_await_duration_ms: 500 }
  bindings:
    - { name: cron, handler: App\Handler\CronHandler }  # route defaults to /cron
  jobs:
    - { name: nightly-report, handler: App\Handler\ReportHandler }
    - { name: '*', handler: App\Handler\AnyJobHandler } # every job without a handler of its own
```

Escape literal `%` as `%%` in Symfony `dapr:` configuration values; for example, topic `%name%` is written `%%name%%`.

```php
// config/routes/dapr.php
return static function (Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void {
    $routes->import('.', 'dapr');
};
```

The `dapr` route loader registers one Symfony route per route of `DaprAppHandler::routes()`, all served by
`Dapr\Bridge\Symfony\Controller\DaprCallbackController`, which converts the request to PSR-7 and the response back.
The routes get priorities that keep the handler's order, so an application route such as `/{page}` cannot shadow
`/healthz` or a binding. A subscription without a `handler` gets no route: your own controller serves its `route`.

Handlers are service IDs, a `TopicHandler`, `InputBindingHandler` or `JobHandler` each. They can stay private and are
built when their first event arrives. A missing service, an invalid duration, an unknown actor class or two actors
with one type fail when the container is built. The bundle needs a `Psr\Log\LoggerInterface` service, which
FrameworkBundle provides. Override `Dapr\Actors\HealthCheck` with your own service to answer `GET /healthz`.

Four things to know:

- The sidecar calls these routes, not your users. Keep them outside your firewall and any app authentication, and set
  `APP_API_TOKEN` so the handler checks the `dapr-api-token` header the sidecar sends.
- The actor `type` has to be the name the sidecar uses, and the short class name is only a default. If an actor's
  `getType()` returns another name, set `type` to it.
- Symfony decodes `%2F` before it matches a path. Everything under `/actors/` and `/job/` is the sidecar's, so the
  loader lets those placeholders accept slashes and the handler decodes actor IDs and job names itself. A `{placeholder}`
  that you put in the `route` of a binding or subscription keeps Symfony's default, so it does not match `%2F`. Use
  literal routes, which is what the sidecar calls.
- Symfony matches the decoded path, so the loader registers literal segments decoded. A pubsub, topic or custom route
  with a space, `:` or other encoded character is reached. A name containing `%2F` is also reached by the same path
  with a real `/`, which the handler answers with its own `404`, and an application route with that exact decoded path
  is shadowed.
- Symfony's routing runs before the handler, so it can answer a request the handler never sees. A wrong method on a
  Dapr path, such as `GET /dapr/subscribe` sent as `POST`, gets Symfony's `405` and not the handler's.

Duration values are not resolved from `%env()%` placeholders, because the container needs them to build a
`DateInterval`.

## Laravel

`Dapr\Bridge\Laravel\DaprServiceProvider` builds the same handler from `config/dapr.php` and registers its routes. It
needs `illuminate/routing`, `illuminate/http` and `symfony/http-foundation`, which a Laravel app already has.

```php
// bootstrap/providers.php
return [App\Providers\AppServiceProvider::class, Dapr\Bridge\Laravel\DaprServiceProvider::class];
```

Publish the config with `php artisan vendor:publish --tag=dapr-config`. The keys mirror the Symfony bundle's:

```php
// config/dapr.php
return [
    'routes' => [
        'enabled' => true,                               // false registers no routes
        'middleware' => [],                              // added to every Dapr route, for example ['throttle:api']
    ],
    'actors' => [
        ['class' => App\Actors\Counter::class],          // the Dapr type defaults to the short class name: "Counter"
        ['class' => App\Actors\Cart::class, 'type' => 'ShoppingCart'],
    ],
    'actors_config' => [
        'idle_timeout' => 3600,                          // integer seconds or an ISO 8601 duration; months and years are rejected
        'scan_interval' => 'PT30S',
        'drain_timeout' => 'PT1M',
        'drain_enabled' => true,
        'reminders_storage_partitions' => 3,
        'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
    ],
    'subscriptions' => [
        [
            'pubsub_name' => 'pubsub',
            'topic' => 'orders',
            'handler' => App\Dapr\OrderHandler::class,   // omit it to only declare the subscription
            'route' => '/orders',                        // defaults to /dapr/pubsub/{pubsub_name}/{topic}
            'metadata' => ['rawPayload' => true],
            'dead_letter_topic' => 'orders-dead',
            'bulk' => ['enabled' => true, 'max_messages_count' => 10, 'max_await_duration_ms' => 500],
        ],
    ],
    'bindings' => [
        ['name' => 'cron', 'handler' => App\Dapr\CronHandler::class],     // route defaults to /cron
    ],
    'jobs' => [
        ['name' => 'nightly-report', 'handler' => App\Dapr\ReportHandler::class],
        ['name' => '*', 'handler' => App\Dapr\AnyJobHandler::class],      // every job without a handler of its own
    ],
];
```

On boot the provider registers one route per route of `DaprAppHandler::routes()`. All of them are served by
`Dapr\Bridge\Laravel\Controller\DaprCallbackController`, an invokable class that converts the request to PSR-7 and the
response back, so `php artisan route:cache` works. They are named `dapr.callback.<n>`; `php artisan route:list --name=dapr`
shows them. The handler is a singleton, and the `TopicHandler`, `InputBindingHandler` and `JobHandler` classes you list
are resolved through the container when their first event arrives, so a handler can type-hint any service. An entry
can also name a container binding instead of a class.

Things to know:

- The routes are **not** in the `web` group, on purpose: its `VerifyCsrfToken` middleware would refuse the sidecar's
  POSTs with `419`. Put your own middleware in `dapr.routes.middleware`, and keep the routes out of any user
  authentication. Set `APP_API_TOKEN` so the handler checks the `dapr-api-token` header the sidecar sends. With
  `dapr.routes.enabled` set to `false` nothing is registered and you route the paths from `DaprAppHandler::routes()`
  yourself.
- The routes are registered while the provider boots, before your route files load, so a route such as
  `Route::get('/{page}')` cannot shadow `/healthz` or a binding. An app that runs `route:cache` has them in the
  cache; run `route:cache` again after changing `config/dapr.php`.
- The actor `type` has to be the name the sidecar uses, and the short class name is only a default. If an actor's
  `getType()` returns another name, set `type` to it.
- Laravel decodes `%2F` before it matches a path. Everything under `/actors/` and `/job/` is the sidecar's, so the
  placeholders of those routes accept slashes and the handler decodes actor IDs and job names itself. A `{placeholder}`
  in the `route` of a binding or subscription keeps Laravel's default, so it does not match `%2F`. Use literal routes,
  which is what the sidecar calls.
- Laravel's router runs before the handler, so it can answer a request the handler never sees. A wrong method on a
  Dapr path, such as `POST /dapr/subscribe`, gets Laravel's `405` and not the handler's.
- Invalid config fails with an `InvalidArgumentException` that names the key, when the object built from it is first
  resolved: `ActorConfig` for `actors` and `actors_config`, the callback registry for the rest. Durations also take the
  digit string that `env()` returns, such as `env('DAPR_IDLE_TIMEOUT', 3600)`.

# Accessing Secrets

You can access secrets easily:

```php
<?php

// retrieve a single secret
$client->secret->getSecret(storeName: 'kubernetes', key: 'test');

// retrieve all secrets
$client->secret->getBulkSecret(storeName: 'kubernetes');
```

# Accessing State

There are several ways to access state. You can access state directly via the client or abstract access via an object.

## Accessing State Directly

```php
['value' => $value, 'etag' => $etag] = $client->state->getStateAndEtag(storeName: 'statestore', key: 'key', asType: SomeClass::class, consistency: \Dapr\Consistency\EventualLastWrite::instance());
$value = $client->state->getState(storeName: 'statestore', key: 'key', asType: 'string', consistency: \Dapr\Consistency\StrongFirstWrite::instance())
```

## Abstract via Object

```php
<?php
#[\Dapr\State\Attributes\StateStore('statestore', \Dapr\Consistency\EventualLastWrite::class)]
class MyState {
    /**
     * @var string 
     */
    public string $string_value;
    
    /**
     * @var ComplexType[] 
     */
    #[\Dapr\Deserialization\Attributes\ArrayOf(ComplexType::class)] 
    public array $complex_type;
    
    /**
      * @var SomeObject 
      */
    public SomeObject $object_type;
    
    /**
     * @var int 
     */
    public int $counter = 0;

    /**
     * Increment the counter
     * @param int $amount Amount to increment by
     */
    public function increment(int $amount = 1): void {
        $this->counter += $amount;
    }
}

$stateManager->saveState(storeName: 'statestore', item: new \Dapr\State\StateItem(key: $key, value: $body));
$stateManager->saveObject(new MyState);
$item = $stateManager->getState(storeName: 'statestore', key: $key);
$value = $item->value;
```

## Transactional State

You can also use transactional state to interact with state objects by extending `TransactionalState` with our state
objects or commit transactions directly.

### Directly with the client

```php
$transaction = [
    \Dapr\Client\StateTransactionRequest::upsert(key: 'key', value: $client->serializer->as_json($new_value)),
    \Dapr\Client\StateTransactionRequest::delete(key: 'key');
];
$client->executeStateTransaction(storeName: 'statestore', operations: $transaction);
```

### Abstracted via an Object

```php
#[\Dapr\State\Attributes\StateStore('statestore', \Dapr\Consistency\StrongFirstWrite::class)]
class SomeState extends \Dapr\State\TransactionalState {
    public string $value;
    public function ok(): void {
        $this->value = 'ok';
    }
}

$state = new SomeState($stateManager, $logger);
$state->begin();
$state->value = 'not-ok';
$state->ok();
$state->commit();
```

# Actors

Actors are fully implemented and quite powerful. In order to define an actor, you must first define the interface.
You'll likely want to put this in a separate library for easy calling from other services.

```php
<?php
/**
 * Actor that keeps a count
 */
 #[\Dapr\Actors\Attributes\DaprType('ExampleActor')]
interface ICounter {
    /**
     * Increment a counter
     */
    public function increment(int $amount): void;
}
```

Once the interface is defined, you'll need to implement the behavior and register the actor.

```php
<?php

class CountState extends \Dapr\Actors\ActorState {
    public int $count = 0;
}

#[\Dapr\Actors\Attributes\DaprType('Counter')]
class Counter extends \Dapr\Actors\Actor implements ICounter {
    /**
     * Initialize the class
     */
    public function __construct(string $id, private CountState $state) {
        parent::__construct($id);
    }

    /**
     * Increment the count by 1
     */
    public function increment(int $amount): void {
        $this->state->count += $amount;
    }
}

// register the actor with the handler that serves the sidecar's actor callbacks
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->actors(['Counter' => Counter::class])
    ->build();
```

See [Hosting the app callbacks](#hosting-the-app-callbacks) for mounting `$handler`.

The state to inject is read from the constructor arguments, the state must derive from `ActorState` to be injected. You
may use as many state classes as you'd like. State is automatically saved for you if you make any changes to it during
the method call using transactional state.

The `Actor` base class gives you access to some helper functions and saves you from writing some boiler-plate. You may
also implement `IActor` and use the `ActorTrait` as well.

## Building actors without a container

The actor runtime creates actors, their state objects and the cache through `Dapr\Actors\ObjectFactory`. The core
default, `ConstructorObjectFactory`, calls constructors directly, so it needs no container. It fills each constructor
parameter from the runtime arguments (the state objects and `id`), then from the services you register by class or
interface name, then from the parameter's default value. It does not autowire recursively.

```php
<?php

$factory = new \Dapr\Actors\ConstructorObjectFactory([
    \Dapr\Client\Handlers\ActorHandler::class => $actorHandler,
    \Psr\Log\LoggerInterface::class => $logger, // needed by every ActorState
    Mailer::class => $mailer, // an extra service that your actor or state type-hints
]);
$config = new \Dapr\Actors\ActorConfig(['Counter' => Counter::class]);
$runtime = new \Dapr\Actors\ActorRuntime(
    $config,
    new \Dapr\Actors\ActorStateManager($config, $factory, $logger),
    $factory,
    $logger,
);
```

Hosts with a container bind `ObjectFactory` to an adapter, so actors can type-hint their own services:

| Host | Adapter | How actor dependencies resolve |
| --- | --- | --- |
| php-di (`examples/config.php`) | `Dapr\Bridge\PhpDi\PhpDiObjectFactory` | php-di autowires the actor, state and cache classes. |
| Laravel (`DaprServiceProvider`) | `Dapr\Bridge\Laravel\LaravelObjectFactory` | The Laravel container autowires them. |
| Symfony (`DaprBundle`) | `Dapr\Bridge\Psr11\Psr11ObjectFactory` | The SDK builds them. A service locator supplies their type-hinted services, including private ones. |

On Symfony, a runtime-built object cannot be a service, so actor and state constructors may only type-hint classes or
interfaces that exist as services, plus the runtime arguments. Scalar parameters need a default value.

### Migrating from `DI\FactoryInterface`

`ActorRuntime` and `ActorStateManager` used to take a `DI\FactoryInterface`. They now take an `ObjectFactory`. If you
construct them yourself and have a php-di container, wrap it in `PhpDiObjectFactory`:

```php
<?php

// before
$runtime = new \Dapr\Actors\ActorRuntime($config, new \Dapr\Actors\ActorStateManager($config, $container, $logger), $container, $logger);

// after
$factory = new \Dapr\Bridge\PhpDi\PhpDiObjectFactory($container);
$runtime = new \Dapr\Actors\ActorRuntime($config, new \Dapr\Actors\ActorStateManager($config, $factory, $logger), $factory, $logger);
```

If you build the container from `examples/config.php`, it already binds `ObjectFactory` to `PhpDiObjectFactory`, so no
change is needed. Custom definitions that autowire `ActorRuntime` or `ActorStateManager` need the same `ObjectFactory`
binding.

## Calling an Actor

In order to call an actor, simply call the `ActorProxy` and get a proxy object:

```php
<?php
use Dapr\Actors\ActorProxy;

$actorProxy = new ActorProxy($client->actor, $logger);
$counter = $actorProxy->get(ICounter::class, $actorId, 'Counter');
$counter->increment($amount);
```

You can also call an actor without an interface:

```php
$client->invokeActorMethod(
    httpMethod: 'GET', 
    actor: new \Dapr\Actors\ActorReference(id: 'id', actor_type: 'Counter'), 
    method: 'increment', 
    parameter: 1
 );
```

## Actor Limitations

1. There's no re-entrance to an actor, by default. You'll need to enable it in the `ActorConfig`
   and [in Dapr](https://docs.dapr.io/operations/support/support-preview-features/).
2. By design, static functions don't work.
3. There's overhead cost in calling "getter" functions.

More detail here: https://docs.dapr.io/developing-applications/building-blocks/actors/actors-overview/

# Pub/Sub

Delivering events around your application is an important aspect of any application. This is supported by Dapr, and
implemented in this SDK.

## Publishing

In order to publish an event, you just instantiate the `Topic` object:

```php
<?php
$topic = new \Dapr\PubSub\Topic(pubsub: 'pubsub', topic: 'topic', client: $client);
$topic->publish(['message' => 'arrive at dawn']);
```

or you can use the new client like:

```php
$client->publishEvent(pubsubName: 'pubsub', topicName: 'topic', data: ['message' => 'arrive at dawn'], contentType: 'application/json');
```

## Subscribing

```php
$handler = (new \Dapr\AppCallback\DaprAppBuilder())
    ->topic(
        new \Dapr\PubSub\Subscription('redis-pubsub', 'my-topic', '/receive-message'),
        static function (\Dapr\AppCallback\TopicEvent $event): \Dapr\AppCallback\DeliveryStatus {
            // do something with $event->event, the CloudEvent
            return \Dapr\AppCallback\DeliveryStatus::SUCCESS;
        },
    )
    ->build();
```

The handler answers `/dapr/subscribe` and the `/receive-message` delivery, including bulk subscriptions
(`Subscription::$bulkSubscribe`). Return `DeliveryStatus::RETRY` to have the sidecar redeliver, or `DROP` to discard.

## Using the new client

```php
$builder = new \DI\ContainerBuilder();
$builder->addDefinitions('vendor/dapr/php-sdk/examples/config.php');
$container = $builder->build();
$client = $container->get(\Dapr\Client\DaprClient::class);
```

# Workflows

Workflows are generator functions that the sidecar's durable task engine runs. Activities do the work with side
effects. Workflows and activities run in a worker process that needs `ext-grpc`, `grpc/grpc` and
`google/protobuf` (see the requirements at the top).

```php
$runtime = new \Dapr\Workflow\Runtime\WorkflowRuntime(daprHost: 'localhost', daprPort: '50001');

$runtime->registerWorkflow('Checkout', static function (WorkflowContext $ctx, array $order): \Generator {
    $payment = yield $ctx->callActivity('Charge', $order);

    return ['paid' => $payment];
});
$runtime->registerActivity('Charge', static fn(ActivityContext $ctx, array $order): string => 'receipt-1');

$runtime->start(); // blocks and serves work items until stop() or a fatal connection error
```

A runtime serves once: `stop()` asks it to finish the work item in progress, and after `start()` returns you create a
new `WorkflowRuntime` to serve again.

`examples/workflow-worker` is a complete worker with a Docker setup and a script that starts workflows.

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

See also [Deterministic workflow ID migration](#deterministic-workflow-id-migration).

## Fan-out and fan-in

`callActivity()`, `callChildWorkflow()`, `createTimer()` and `waitForExternalEvent()` return a `Task`. Calling them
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

## Known limitations

- Rerunning a workflow with the workflow rerun API is unreliable for workflows that use timed external-event waits
  (`waitForExternalEvent` with a timeout). Dapr v1.19.1 rebuilds the history of a rerun with the scheduling events
  after the copied raised events, so an event can appear before the timer that originally preceded it. The rerun may
  then fail with `NonDeterministicWorkflowException` or take a different event-versus-timeout decision. The SDK does
  not try to work around this.
- After continue-as-new, events carried over to the new generation keep their order per event name. The order across
  different event names may differ from the order in which the previous generation received them.

# Development

## Serialization and typed responses

State, actor, and binding handlers hydrate requested DTO and scalar-backed date
types through the shared hydrator. Constructor arguments and remaining writable
public DTO properties are populated recursively. Dates use ISO-8601 strings with
six fractional digits; intervals preserve sign and fractional seconds. Backed
enums retain their native scalar JSON format. Cyclic values and values exceeding
the normalization limit of 128 levels throw `JsonException`.

## Actor activation lifetime

An `ActorRuntime` retains each activated actor and its state until deactivation
or a failed turn. Keep the runtime alive across requests in a long-lived worker
to preserve activation-local fields. A fresh runtime (including ordinary
per-request PHP) creates a fresh local activation; hooks must therefore be
idempotent across process restarts and must not promise a once-only external
side effect over the distributed actor's lifetime.

## Deterministic workflow ID migration

`WorkflowContext::getRandomId()` defaults to the legacy task-position algorithm
so previously recorded workflow histories replay unchanged. This legacy mode
can repeat IDs when called more than once without scheduling another task.
For new workflows, select version 2 to obtain a distinct replay-stable ID on
every call, and persist the choice in the workflow input:

```php
// Start new executions with ['randomIdVersion' => 2] as part of their input.
$id = $context->getRandomId('entity', version: $input['randomIdVersion'] ?? 1);
```

Do not change the version for an execution already in progress. Executions
started with the short-lived unversioned call-counter implementation must be
drained before deploying this change or explicitly migrated to version 2.

## Tests

Simply run `composer test` to run the unit tests. You can lint using `composer lint`.
`composer test:coverage` writes `coverage.xml` and needs Xdebug or PCOV.

## Integration tests

CI runs PHP 8.5 and the gRPC extension on the GitHub runner, with prebuilt Dapr and Redis containers.
It does not build or upload Docker images. On Linux, the same setup can be run with Docker Compose,
PHP 8.5 (including `grpc`, `mbstring`, `curl`, `zip` and `pcntl`) and Composer installed:

```bash
composer install
bash .github/scripts/integration.sh
```

The script uses local ports 6379, 9502, 3500, 50001, 50006 and 50007, and cleans up its containers
and PHP workers when it exits. The full suite fails if any test is skipped.

The actor and secrets example jobs use the prebuilt `serversideup/php:8.5-frankenphp` image, pinned
to a tested digest. Prepare their dependencies with `php update-examples.php`, then start either
example without building an image:

```bash
cd examples/actor # or examples/secrets
docker compose -f docker-compose.yml -f ../docker-compose.common.yml up -d --no-build
php test.php
docker compose -f docker-compose.yml -f ../docker-compose.common.yml down -v
```

The devcontainer remains available for a fully containerized development environment:

You need [`docker-compose`](https://docs.docker.com/compose/gettingstarted/) and [`jq`](https://stedolan.github.io/jq/)

Build and start the environment, then run the integration tests and clean up.

```bash
make
```

You should see output like:

```json
{
  "/test/actors": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "Empty actor should have no data: ": "✔",
      "Actor should have data: ": "✔",
      "Reminder should increment: ": "✔",
      "time formats are delivered ok: ": "✔",
      "Timer should increment: ": "✔",
      "[object] saved array should match: ": "✔",
      "[object] saved string should match: ": "✔",
      "actor can return a simple value: ": "✔"
    }
  },
  "/test/binding": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "we should have received at least one cron: ": "✔"
    }
  },
  "/test/invoke": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "Should receive a 200 response: ": "✔",
      "Static function should receive json string: ": "✔"
    }
  },
  "/test/pubsub": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "simple-test": {
        "sub received message: ": "✔",
        "Received this data": {
          "id": "57b4a889-3cbb-4d5d-a6fe-7574b097c34c",
          "source": "dev",
          "specversion": "1.0",
          "type": "com.dapr.event.sent",
          "datacontenttype": "application/json",
          "data": [
            "test_event"
          ],
          "traceid": "00-222a0988ecf9d53a006a35f961229788-6706c11d588c6da2-00"
        },
        "should be valid cloud event: ": "✔"
      },
      "Testing custom cloud event": {
        "sub received message: ": "✔",
        "Received this raw data": {
          "id": "123",
          "source": "http://example.com",
          "specversion": "1.0",
          "type": "com.example.test",
          "datacontenttype": "application/json",
          "subject": "yolo",
          "time": "2021-02-21T09:32:35+00:00Z",
          "data": [
            "yolo"
          ],
          "traceid": "00-222a0988ecf9d53a006a35f961229788-a0880db7ab9a97d3-00"
        },
        "Expecting this data": {
          "id": "123",
          "source": "http://example.com",
          "specversion": "1.0",
          "type": "com.example.test",
          "datacontenttype": "application/json",
          "subject": "yolo",
          "time": "2021-02-21T09:32:35+00:00Z",
          "data": [
            "yolo"
          ]
        },
        "Received this decoded data": {
          "id": "123",
          "source": "http://example.com",
          "specversion": "1.0",
          "type": "com.example.test",
          "datacontenttype": "application/json",
          "subject": "yolo",
          "time": "2021-02-21T09:32:35+00:00Z",
          "data": [
            "yolo"
          ]
        },
        "Event should be the same event we sent, minus the trace id.: ": "✔"
      },
      "Publishing raw event": {
        "sub received message: ": "✔",
        "Received this data": {
          "id": "01e9fef4-7774-4684-9249-cdce032a2713",
          "source": "dev",
          "specversion": "1.0",
          "type": "com.dapr.event.sent",
          "datacontenttype": "application/json",
          "data": {
            "datacontenttype": "text/xml",
            "data": "<note><to>User1</to><from>user2</from><message>hi</message></note>",
            "specversion": "1.0",
            "type": "xml.message",
            "source": "https://example.com/message",
            "subject": "Test XML Message",
            "id": "id-1234-5678-9101",
            "time": "2020-09-23T06:23:21Z"
          },
          "traceid": "00-222a0988ecf9d53a006a35f961229788-d90a5a50ffa8c104-00"
        }
      },
      "Binary response": {
        "raw": {
          "id": "3a5936e4-9bce-41e5-b344-f7e9bfb186f5",
          "source": "dev",
          "specversion": "1.0",
          "type": "com.dapr.event.sent",
          "datacontenttype": "application/json",
          "data": "raw data",
          "traceid": "00-222a0988ecf9d53a006a35f961229788-d579f3a753fa6b45-00"
        },
        "Data properly decoded: ": "✔"
      }
    }
  },
  "/test/state/concurrency": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "initial value correct: ": "✔",
      "Starting from 0: ": "✔",
      "last-write update succeeds: ": "✔",
      "first-write update fails": "✔"
    }
  },
  "/test/state": {
    "status": {
      "test completed successfully: ": "✔"
    },
    "results": {
      "state is empty: ": "✔",
      "initial state is correct: ": "✔",
      "saved correct state: ": "✔",
      "properly loaded saved state: ": "✔",
      "prefix should work: ": "✔",
      "single key read with default: ": "✔",
      "single key write: ": "✔"
    }
  }
}
```
