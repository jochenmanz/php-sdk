# Integration

The sidecar calls your app to deliver events, jobs, input bindings, actor calls and the calls of other apps. One object
answers all of them, the **app handler** (`Dapr\AppCallback\DaprAppHandler`). In plain PHP you build it in your front
controller; the Symfony bundle and the Laravel provider do this for you.

- [Plain PHP](#plain-php), [Symfony](#symfony), [Laravel](#laravel)
- [Handlers](#handlers): your code for each kind of callback
- [Several PHP workers](#several-php-workers), which every app with callbacks needs
- [Tokens](#tokens), which protect your app and its sidecar
- [Configuration updates](#configuration-updates) as callbacks
- [Tracing](#tracing) across apps
- [Reference](#reference): routes and how requests are matched

You can also receive events and host actors without a web server, see [Workers](workers.md).

## Plain PHP

```php
// public/index.php
require __DIR__ . '/../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use GuzzleHttp\Psr7\ServerRequest;

$handler = new DaprAppBuilder()
    ->subscriber(OrderHandler::class) // a class with #[Subscription]
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
```

[Your first Dapr app](getting-started.md) shows a complete project, and
[`examples/frameworkless`](https://github.com/jochenmanz/php-sdk/tree/main/examples/frameworkless) every kind of handler. The
app handler is a PSR-15 `RequestHandlerInterface`, so any framework or server that speaks PSR-7 can use it. In a long-running
server, build it once per process.

| Method of `DaprAppBuilder` | Use |
| --- | --- |
| `fallback($psr15Handler)` | Serves every request that is not a callback: your own routes. Without it, they get a `404`. |
| `service(Mailer::class, $mailer)` | Offers an object to the constructors of handler and actor classes. `DaprClient` and the PSR-3 logger are always there. |
| `daprClient($client)` | Uses your client instead of `DaprClient::create()`. |
| `logger($psr3Logger)` | Receives failures. Without it, they go to PHP's error log. |
| `objectFactory($factory)` | Builds actors and handlers with a [container](actors.md#dependencies). |
| `healthCheck($check)` | Decides what `GET /healthz` answers. |

## Handlers

| Callback | In plain PHP | Interface of a handler class | Key in Symfony and Laravel |
| --- | --- | --- | --- |
| [Event of a topic](pubsub.md#subscribing) | `subscriber()`, `topic()` | `TopicHandler` | `subscriptions` |
| [Call from another app](building-blocks.md#service-invocation) | `invocation()` | `InvocationHandler` | `invocations` |
| [Job](building-blocks.md#jobs) | `job()`, `anyJob()` | `JobHandler` | `jobs` |
| [Input binding](building-blocks.md#bindings) | `binding()` | `InputBindingHandler` | `bindings` |
| [Actor](actors.md) | `actors()` | `Actor` | `actors` |
| [Workflow and activity](workflows.md#where-the-work-runs) | `workflows()` | none, an invokable class | `workflows`, `activities` |

A handler is a closure, an object or a class name. Static analysis reports a closure whose parameter or result does not fit.
A class is built when its first callback arrives:

```php
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\JobHandler;
use Dapr\Client\DaprClient;

final readonly class ReportHandler implements JobHandler
{
    public function __construct(
        private DaprClient $dapr,
    ) {}

    public function handle(JobEvent $event): void
    {
        $request = $event->dataAs(ReportRequest::class); // or $event->data for the decoded JSON
    }
}

$handler = new DaprAppBuilder()
    ->job('nightly-report', ReportHandler::class)
    ->binding('cron', static function (BindingEvent $event): void {
        error_log('the binding component "cron" fired');
    })
    ->build();
```

Every event object has `dataAs()`, which builds one of your classes from the payload
([typed values](client.md#typed-values)). When a handler throws, the sidecar gets a `500` without details, the exception is
logged, and Dapr treats the callback as failed. If the payload of an invoked method does not fit the class, the caller gets a
`400`.

A subscription without a handler, `topic($subscription)`, is only announced to Dapr. Your fallback or framework then serves its
path. A fallback is behind the [app token](#tokens) like every callback, but a route of Symfony or Laravel is not.
[Check the token there](#routes-of-your-own) yourself.

## Symfony

1. Register the bundle:

   ```php
   // config/bundles.php
   return [
       // ...
       Dapr\Bridge\Symfony\DaprBundle::class => ['all' => true],
   ];
   ```

2. Import the routes of the callbacks:

   ```php
   // config/routes/dapr.php
   return static function (Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void {
       $routes->import('.', 'dapr');
   };
   ```

3. Write a [handler with `#[Subscription]`](pubsub.md#subscribing) anywhere in `src/`. It is found by itself. Inject
   `Dapr\Client\DaprClient` and `Dapr\Actors\ActorProxy` wherever you need them.

`php bin/console debug:router` lists the routes of the callbacks, whose names start with `dapr_`. The
[Symfony example](https://github.com/jochenmanz/php-sdk/tree/main/examples/symfony) is a small app with an actor and an event
handler.

In production, keep these routes out of your firewall and set [`APP_API_TOKEN`](#tokens), so that they accept only
calls that come through the sidecar.

Everything else goes into the configuration, where every key is optional:

```yaml
# config/packages/dapr.yaml
dapr:
  client: { timeout: 10, connect_timeout: 2, retries: 3, log_calls: true }   # the injected DaprClient; all optional
  actor_proxies: [App\Actor\CounterInterface]           # proxies generated during cache:warmup
  actors:
    - { class: App\Actor\Counter }                      # the Dapr type defaults to the short class name: "Counter"
    - { class: App\Actor\Cart, type: ShoppingCart }
  actors_config:
    idle_timeout: 3600           # integer seconds or an ISO 8601 duration; months and years are rejected
    scan_interval: PT30S
    drain_timeout: PT1M
    drain_enabled: true
    keep_active: false           # true only for one long-running process, see actors.md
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
    - { name: '*', handler: App\Handler\AnyJobHandler } # every job without a dedicated handler
  invocations:                                          # methods other apps call through service invocation
    - { method: 'orders/{id}', handler: App\Handler\GetOrder, http_methods: [GET] } # default: every common method
  workflows: { Checkout: App\Workflow\Checkout }        # invokable classes, run by dapr:workflows
  activities: { Charge: App\Workflow\Charge }
  transports:                                           # see "Symfony integrations"
    messenger: false
    lock_store: false
    cache: false
```

- **Handlers** are service IDs and may be private. A missing service, an unknown actor class or a duplicate actor type fails
  when the container is built.
- **Actors** get services through their constructors like other classes, but the SDK creates them. They need no
  service definition.
- **Names and durations:** write a literal `%` as `%%`. A duration cannot come from `%env()%`, because it is checked when the
  container is built.
- **Health:** define your own `Dapr\Actors\HealthCheck` service to change what `GET /healthz` answers.
- **Slashes in names:** Symfony decodes `%2F` before it matches a route. Actor IDs and job names may contain slashes, but give a
  binding or a subscription with a slash in its name an explicit `route`.

## Laravel

1. Register the provider:

   ```php
   // bootstrap/providers.php
   return [
       App\Providers\AppServiceProvider::class,
       Dapr\Bridge\Laravel\DaprServiceProvider::class,
   ];
   ```

2. Publish the configuration, `config/dapr.php`:

   ```bash
   php artisan vendor:publish --tag=dapr-config
   ```

3. Write a [handler with `#[Subscription]`](pubsub.md#subscribing), for example `App\Dapr\OrderHandler`, and list it under
   `subscriptions`: `'subscriptions' => [App\Dapr\OrderHandler::class]`. Type-hint `Dapr\Client\DaprClient` and
   `Dapr\Actors\ActorProxy` wherever you need them.

The [Laravel example](https://github.com/jochenmanz/php-sdk/tree/main/examples/laravel-rust) is a small app whose actor is called by an
app in Rust.

`php artisan route:list --name=dapr` lists the routes of the callbacks. They are outside the `web` group, so CSRF protection
does not reject the sidecar. In production, set [`APP_API_TOKEN`](#tokens), so that they accept only calls that
come through the sidecar.

`php artisan config:cache` stores the tokens and `DAPR_*` variables that it finds, in the `.env` file or in the environment.
Variables of the running container win over them. So if you cache the configuration while you build an image, set the variables
only in the container: the cached ones would be readable in the image, and stay in use where the container has none.

All keys of the configuration, each of them optional:

```php
// config/dapr.php
return [
    'routes' => [
        'enabled' => true,                               // false registers no routes
        'middleware' => [],                              // added to every Dapr route, for example ['throttle:api']
    ],
    // The injected DaprClient: seconds for a whole call, the connection, and retries of idempotent calls.
    'client' => ['timeout' => 10, 'connect_timeout' => 2, 'retries' => 3, 'log_calls' => true],
    'actor_proxies' => [App\Actors\CounterInterface::class],   // generated by `php artisan dapr:proxies`
    'actor_proxy_cache_dir' => null,                    // defaults to storage/framework/cache/dapr-proxies
    'actors' => [
        ['class' => App\Actors\Counter::class],          // the Dapr type defaults to the short class name: "Counter"
        ['class' => App\Actors\Cart::class, 'type' => 'ShoppingCart'],
    ],
    'actors_config' => [
        'idle_timeout' => 3600,                          // integer seconds or an ISO 8601 duration; months and years are rejected
        'scan_interval' => 'PT30S',
        'drain_timeout' => 'PT1M',
        'drain_enabled' => true,
        'keep_active' => false,                          // true only for one long-running process, see actors.md
        'reminders_storage_partitions' => 3,
        'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
    ],
    'subscriptions' => [
        App\Dapr\PaymentHandler::class,                 // a class that names its topics with #[Subscription]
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
        ['name' => '*', 'handler' => App\Dapr\AnyJobHandler::class],      // every job without a dedicated handler
    ],
    'invocations' => [                                   // methods other apps call through service invocation
        ['method' => 'orders/{id}', 'handler' => App\Dapr\GetOrder::class, 'http_methods' => ['GET']],
    ],
    'workflows' => ['Checkout' => App\Workflow\Checkout::class],   // invokable classes, run by dapr:workflows
    'activities' => ['Charge' => App\Workflow\Charge::class],
];
```

- **Handlers** are class names or container bindings. The container builds them for each callback, unless you bind them as a singleton.
- **Exceptions** that a handler, actor, workflow or activity throws go to the exception handler of your app, as those of a controller do.
  So error trackers and `report()` callbacks work, and `dontReport()` applies.
- **Route cache:** run `php artisan route:cache` again after you change `config/dapr.php`.
- **Routes** are registered before those of your route files, so a catch-all route does not hide them.
- **Durations** may also be digits in a string, as `env()` returns them.
- **Slashes in names:** actor IDs and job names may contain slashes, but give a binding or a subscription with a slash in its
  name an explicit `route`.

## Symfony integrations

Three adapters connect Symfony components to Dapr. Switch them on under `dapr.transports`.

**Messenger** (`messenger: true`) sends messages to a topic with the DSN `dapr://{pubsub_name}/{topic}`. It only sends; receive
events with a [topic handler](pubsub.md#subscribing).

Give the transport a serializer that writes JSON. The default one of Messenger writes PHP's own format, which only PHP with the same
classes can read:

```bash
composer require symfony/messenger symfony/serializer-pack
```

```yaml
# config/packages/messenger.yaml
framework:
  messenger:
    transports:
      orders: { dsn: 'dapr://pubsub/orders', serializer: messenger.transport.symfony_serializer }
    routing: { App\Message\OrderPlaced: orders }
```

The event then holds the properties of the message, so a handler reads it with `$event->dataAs(OrderPlaced::class)`. The
stamps of Messenger are not sent. Dapr cannot delay an event, so a message with a `DelayStamp` throws an exception;
schedule a [job](building-blocks.md#jobs) that sends it instead. When Dapr does not accept an event, the transport throws Messenger's
`TransportException`.

`messenger:consume --all` leaves the transport out. If its DSN comes from an environment variable, add `--exclude-receivers=orders`.

**Cache** (`cache: true`) registers `Dapr\Bridge\Symfony\Cache\DaprCachePool`, which keeps its values in a state store, by default
`statestore` with the key prefix `cache:`. Inject it, or put pools of your own on top, also with tags:

```bash
composer require symfony/cache
```

```yaml
# config/packages/cache.yaml
framework:
  cache:
    pools:
      cache.prices: { adapter: cache.adapter.psr6, provider: Dapr\Bridge\Symfony\Cache\DaprCachePool, tags: true }
```

- A cache that cannot be reached does not fail your page: reads are misses, writes return `false`, and the log gets a warning. A sidecar
  that hangs costs the `timeout` of the client for each call, so set a short one.
- Entries stay for ever unless you call `expiresAfter()` or give your pool a `default_lifetime`. The latter needs `tags: true`, because
  Symfony ignores it in `get()` on a pool without tags.
- Scalars and arrays work at once. To cache objects, pass a `$serializationKey`, which signs them.
- `save()` returns `false` for a value that contains more than 100,000 arrays and objects, or that nests them deeper than 128
  levels.
- `clear()` and `cache:pool:clear cache.prices` empty the pool, together with every other pool on the same `DaprCachePool`. Each
  process notices with its next request or message, and a command of yours that runs on when it calls `reset()` on the pool. To clear one pool alone, invalidate a tag, or give it a `DaprCachePool` with a
  `$prefix` of its own.
- Dapr cannot list keys, so a cleared entry is only hidden. It stays in the store until it expires, and without a lifetime for ever.
- Each request reads one key more than you ask for, which tells whether the pool was cleared.

**Lock** (`lock_store: true`) registers `Dapr\Bridge\Symfony\Lock\DaprLockStore`; pass it to a `LockFactory`.

- A lock ends after a fixed time, 300 seconds unless you set `leaseSeconds`. `refresh()` does not extend it.
- When `acquire()` throws, Dapr may still have granted the lock, for example because the answer was lost. Call `release()`, or
  `acquire()` again, which gives that lock back first. Otherwise it stays held until its time ends.
- If Dapr does not confirm a release, the store rejects further use of the key until another `release()` succeeds.
- To release a serialized `Key` in another process, build the store with the same `storeName`, `owner` and `storeIdentity`.
- In a `CombinedStore`, configure its logger, because it hides failed releases, and give two members with the same component
  name and owner a different `storeIdentity`.
- Inside `Concurrent::all()`, a `Key` that one task is still acquiring cannot be used by another: `save()` throws a
  `LockAcquiringException`, and `delete()` a `LockReleasingException`.

## Several PHP workers

While your app waits for the sidecar, the sidecar may call your app, for example when you call an actor that the same app hosts. If every
PHP worker of the server waits like this, none is left to answer, and all requests time out. So have more workers than requests and
callbacks that can wait at the same time.

Dapr's `--app-max-concurrency` limits how many callbacks it sends at once. Callbacks that wait for others count too, so a low limit can
block the app for good. Stay well above the number of nested calls, or leave it unlimited, which is the default.

## Tokens

Two tokens protect the way between the app and its sidecar. Set both in production, with the same values for the sidecar
([Dapr's guide](https://docs.dapr.io/operations/security/app-api-token/)).

| Variable | Protects | Set it for |
| --- | --- | --- |
| `APP_API_TOKEN` | your app: a callback without this token gets a `401`. Without the variable, **anybody who reaches the port can call your handlers**. | the app and the sidecar |
| `DAPR_API_TOKEN` | the sidecar: it only accepts calls with this token, which the client sends for you. | the app and the sidecar |

Only `GET /healthz` works without a token, because health probes send none.

If a callback arrives with a token but the app has none, the SDK logs an error. Some servers do not pass the variables of their
environment on to PHP, so set it in their configuration.

The sidecar adds the app token to everything that it passes on, also to calls from other apps through service invocation. If not
every app in the namespace may call yours, restrict them with
[Dapr's access control](https://docs.dapr.io/operations/configuration/invoke-allowlist/).

### Routes of your own

The SDK checks the token for the callbacks that it serves, and for the fallback of the app handler. If Dapr calls an ordinary route
of your Symfony or Laravel app, for example for a subscription without a handler, check it there:

```php
use Symfony\Component\HttpFoundation\Request; // Laravel's request extends it

final readonly class AppTokenCheck
{
    public function __construct(
        #[\SensitiveParameter]
        private string $token,
    ) {
        if ($token === '') {
            throw new \LogicException('APP_API_TOKEN is not set.');
        }
    }

    public function accepts(Request $request): bool
    {
        return hash_equals($this->token, (string) $request->headers->get('dapr-api-token'));
    }
}
```

In Symfony, pass it `'%env(APP_API_TOKEN)%'`, and in Laravel `getenv('APP_API_TOKEN') ?: config('dapr.environment.APP_API_TOKEN', '')`.
Answer with a `401` if it returns `false`. A [handler](#handlers) needs none of this.

## Configuration updates

An app with a web server can receive changes of the [configuration](building-blocks.md#configuration) as callbacks. In most
apps a [`ConfigurationWorker`](building-blocks.md#configuration) is the better choice, because each change reaches only one PHP
process and Dapr does not repeat a failed callback.

Ask for the changes, and keep the ID to end the subscription later. It also ends when the sidecar restarts:

```php
$subscription = $client->configuration->subscribe(storeName: 'configstore', keys: ['beta']); // all keys without `keys`
$current = $client->configuration->get(storeName: 'configstore', keys: ['beta']); // read once what is there already
// ...
$client->configuration->unsubscribe($subscription->storeName, $subscription->id);
```

The sidecar then sends each change to `POST /configuration/{store}/{key}`, which needs an `--app-port`. A
`Dapr\AppCallback\ConfigurationReceiver` answers this request.

It checks the [token](#tokens) itself. In plain PHP, make it the fallback of the app handler:

```php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;
use Dapr\AppCallback\DaprAppBuilder;

$receiver = new ConfigurationReceiver('configstore', static function (ConfigurationUpdate $update) use ($flags): void {
    foreach ($update->items as $key => $item) {
        $flags->set($key, $item->value, $item->version); // $item->metadata when present
    }
    foreach ($update->deletedKeys as $key) {
        $flags->remove($key);
    }
}, fallback: $yourRoutes); // the receiver passes other requests on

$handler = new DaprAppBuilder()->subscriber(OrderHandler::class)->fallback($receiver)->build();
```

In Symfony and Laravel, add a route of your own that passes the request on:

```php
// Symfony: src/Controller/ConfigurationController.php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ConfigurationController
{
    #[Route('/configuration/configstore/{key}', requirements: ['key' => '.*'], defaults: ['key' => ''], methods: ['POST'])]
    public function __invoke(Request $request, ConfigurationReceiver $receiver, HttpFoundationPsr7Converter $converter): Response
    {
        return $converter->toHttpFoundationResponse($receiver->handle($converter->toPsrRequest($request)));
    }
}
```

```yaml
# Symfony: config/services.yaml. App\Dapr\ApplyFlagUpdate is an invokable class of yours that takes the ConfigurationUpdate
services:
  Dapr\AppCallback\ConfigurationReceiver:
    arguments: [configstore, '@App\Dapr\ApplyFlagUpdate']
```

In Laravel, register the route in `bootstrap/app.php` inside `withRouting(then: ...)`, outside the groups `web` and `api`, and
bind `ConfigurationReceiver` in a service provider:

```php
// app/Http/Controllers/ConfigurationController.php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfigurationController
{
    public function __construct(
        private ConfigurationReceiver $receiver,
        private HttpFoundationPsr7Converter $converter,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $this->converter->toHttpFoundationResponse(
            $this->receiver->handle($this->converter->toPsrRequest($request)),
        );
    }
}

// bootstrap/app.php (inside withRouting(then: ...))
Route::post('/configuration/configstore/{key?}', ConfigurationController::class)->where('key', '.*');

// app/Providers/AppServiceProvider.php (inside register())
$this->app->singleton(ConfigurationReceiver::class, static fn(Application $app): ConfigurationReceiver =>
    new ConfigurationReceiver('configstore', $app->make(\App\Dapr\ApplyFlagUpdate::class)));
```

- An update holds a single key. Several changes arrive in no particular order.
- `deletedKeys` names the keys that were deleted. A Redis key with an empty value looks the same.
- Use simple key names, without `/`, `?`, `#` and `%`: Dapr does not encode them in the path.

## Tracing

Dapr can record how a request travels through your apps
([its guide](https://docs.dapr.io/operations/observability/tracing/) shows how to turn this on). The SDK needs no setting: what a
callback or an activity calls through the client belongs to the same trace as the request, event or workflow that started it.
Services, topics and stores then appear in one picture. The same goes for your other controllers on servers that fill `$_SERVER`
for every request.

### See where your app spends the time

Dapr's own trace shows how long each call took. To see your code between them too, let the app record its part with
[OpenTelemetry](https://opentelemetry.io/docs/languages/php/). Install its SDK and an exporter:

```bash
composer config allow-plugins.tbachert/spi true
composer require open-telemetry/sdk open-telemetry/exporter-otlp guzzlehttp/guzzle
```

Then switch it on in the environment of the app:

```bash
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=shop
OTEL_EXPORTER_OTLP_ENDPOINT=http://localhost:4318
```

There is nothing to set in the Dapr SDK. It now records a span for every callback, every activity and every call to the sidecar, in
the same trace as Dapr's. Spans that you create in a handler appear below the one of the callback. The
[tracing example](https://github.com/jochenmanz/php-sdk/tree/main/examples/tracing) shows two apps in one picture:

```text
  0 ms   77 ms  POST /order                          your app "shop"
  2 ms   59 ms    POST invoke/billing                  calls the sidecar
 11 ms   50 ms      calllocal/billing/charge             Dapr
 24 ms   31 ms        POST /charge                         your app "billing"
 25 ms   30 ms          calculate the price                  a span of your own
 65 ms    2 ms    POST state/statestore
 66 ms    2 ms    POST publish/pubsub
```

- Without these variables nothing is recorded, and calls are as fast as without OpenTelemetry.
- `url.path` of a span holds what is in the address of the call, such as state keys and actor IDs. Values, answers and error
  messages are not recorded.
- Health checks and the turns of a workflow have no span of the SDK. Dapr records the workflow itself.
- OpenTelemetry sends the spans when a request ends, and in between from a long-running worker. The process waits meanwhile, so
  send them to a collector nearby.
- On Swoole, also install `open-telemetry/context-swoole`, which keeps the spans of simultaneous requests apart.
- Spans cannot show which PHP function uses the CPU. A profiler such as
  [Excimer](https://github.com/wikimedia/mediawiki-php-excimer) can.

### Good to know

To use a trace of your own for a call to another app, pass its header:
`$client->invoke->invoke('billing', 'total', headers: ['traceparent' => $traceParent])`.

- A script or command without an incoming request starts a new trace with each call.
- Bulk deliveries over HTTP arrive without a trace. A [`TopicWorker`](pubsub.md#receiving-events-without-a-web-server) has the
  trace of each event.
- On servers that do not fill `$_SERVER`, a fiber that you start yourself inside a callback has no trace. Give it its work through
  `Concurrent::bind()`, see [Concurrency](concurrency.md).
- On Swoole without fibers, coroutines that run at the same time share one trace.

## Reference

| Callback | Route |
| --- | --- |
| Health | `GET /healthz` |
| Topic subscriptions, actor types | `GET /dapr/subscribe`, `GET /dapr/config` |
| Event | `POST /dapr/pubsub/{pubsub}/{topic}`, or the `route` of the subscription and the paths of its routing rules |
| Input binding | `OPTIONS` and `POST /{binding}`, or its `route` |
| Job | `POST /job/{name}` |
| Invoked method | `/{method}`, with the HTTP methods you allow |
| Actor call, timer, reminder, deactivation | `PUT /actors/{type}/{id}/method/...`, `DELETE /actors/{type}/{id}` |
| Work of a [workflow worker](workflows.md#where-the-work-runs) | `POST /dapr/workflow/work-item`; the worker calls it, not the sidecar |

- A path must match exactly; a slash at the end makes a difference. A fixed path wins over one with a placeholder.
- A known path with another HTTP method goes to the fallback. Without a fallback the answer is `405`. Symfony and Laravel give
  this answer themselves.
- With `APP_API_TOKEN` set, a request without the token gets a `401`, including one for the fallback. Only `GET /healthz` is
  exempt.
