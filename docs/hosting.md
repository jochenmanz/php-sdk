# Hosting the app callbacks

The Dapr sidecar calls your app for actor invocations, actor config, health, pub/sub discovery and delivery, input
bindings, scheduled jobs and invoked methods. `Dapr\AppCallback\DaprAppHandler` answers all of them. It is a PSR-15
`RequestHandlerInterface`, so any host that turns its request into a PSR-7 `ServerRequestInterface` can mount it
without a container, router or framework.

Unexpected callback exceptions return HTTP `500` with error code `ERR_CALLBACK_FAILED` and message `Callback failed`.
The handler logs the original exception through the configured logger and replaces invalid UTF-8 in error responses
with the Unicode replacement character. A response middleware that throws produces the same `500`; subsequent
middleware still runs.

`DaprAppBuilder` builds a working handler with defaults for everything. The plain-PHP host below is
[`examples/frameworkless/index.php`](../examples/frameworkless/index.php). Run it from the repository root with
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
| Topic delivery, single and bulk | `POST` to the subscription's route (default `/dapr/pubsub/{pubsub}/{topic}`) and each routing rule path |
| Input binding probe and event | `OPTIONS` and `POST /{binding}` (or the `route` passed to `binding()`) |
| Jobs | `POST /job/{name}`; `anyJob()` handles names without a handler of their own |
| Workflow work items | `POST /dapr/workflow/work-item`, after `workflows()`; called by a [workflow worker](workflows.md#where-the-work-runs), not by the sidecar |
| Service invocation | Registered `/{method}` paths via `invocation()` with their configured HTTP methods |

Topic, binding, job and invocation handlers are closures or `TopicHandler`, `InputBindingHandler`, `JobHandler` and
`InvocationHandler` objects. A string registers a class name that `HandlerResolver` builds on first use (the default
resolver uses `ObjectFactory`). Pass `null` as the topic handler to declare a subscription that your fallback or
framework serves.

Every event object exposes `dataAs(Order::class)`, which hydrates the payload into your class
([typed payloads](pubsub.md#typed-payloads)).

Route matching is exact: query strings are ignored, trailing slashes are not normalized, and literal routes take
precedence over templated ones. Path parameters are percent-decoded once, and literal segments match percent-decoded
on both sides. A request matching a path with the wrong HTTP method falls through to the fallback, or returns `405`
with an `Allow` header if no fallback is configured. `$handler->routes()` exposes the route table for framework bridges.

The handler also enforces `APP_API_TOKEN` verification, tracing header propagation, and actor reentrancy tokens on every
request, including the fallback's. Only `GET /healthz` is exempt from token verification, since the sidecar's health
probe sends no token. Handler instances are reusable across requests, so construct one per worker.

## Symfony

`Dapr\Bridge\Symfony\DaprBundle` builds `DaprAppHandler` from configuration and serves it through Symfony routing.
Install `symfony/routing` and `symfony/http-foundation` alongside the Symfony components the bundle requires. The
[Symfony example](../examples/symfony/README.md) shows a complete kernel with a local sidecar.

```php
// config/bundles.php
return [Dapr\Bridge\Symfony\DaprBundle::class => ['all' => true]];
```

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
    keep_active: false           # true only for one long-running process, see deployment.md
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
  invocations:                                          # methods other apps call through service invocation
    - { method: 'orders/{id}', handler: App\Handler\GetOrder, http_methods: [GET] } # default: every common method
  transports:
    messenger: false                                    # enable DaprPubSubTransportFactory (dapr:// DSN)
    lock_store: false                                   # register DaprLockStore
    cache: false                                        # register DaprCachePool (PSR-6)
```

Escape literal `%` as `%%` in Symfony `dapr:` configuration values (for example, topic `%name%` becomes `%%name%%`).
Duration values cannot use `%env()%` placeholders because the container validates and builds `DateInterval`s at compile
time.

```php
// config/routes/dapr.php
return static function (Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator $routes): void {
    $routes->import('.', 'dapr');
};
```

The `dapr` route loader registers one Symfony route per `DaprAppHandler::routes()` entry, served by
`Dapr\Bridge\Symfony\Controller\DaprCallbackController`, with priorities that keep handler order so catch-all app
routes such as `/{page}` cannot shadow `/healthz` or bindings. A subscription without a `handler` gets no route so your
own controller can serve its `route`.

A service whose class carries the [`#[Subscription]`](pubsub.md#subscribing) attribute is subscribed without an entry
under `subscriptions`, as long as it is autoconfigured (the default for services imported from `src/`).

Handlers are service IDs (`TopicHandler`, `InputBindingHandler`, `JobHandler` or `InvocationHandler`); they can stay private and are built
lazily on first event. Missing services, invalid durations, unknown actor classes or duplicate actor types fail at
container build time. The bundle requires a `Psr\Log\LoggerInterface` service (provided by FrameworkBundle). Override
`Dapr\Actors\HealthCheck` with your own service to customize `GET /healthz`. Exclude actor and actor-state classes from
broad service autowiring imports because the SDK constructs them with runtime arguments and resolves their other
dependencies from a service locator.

Things to know:

- **Firewall & token:** Keep Dapr callback routes outside your firewall and user auth, and set `APP_API_TOKEN` so the
  handler verifies the sidecar's `dapr-api-token` header. The handler reads it with `getenv()`, `$_SERVER` and
  `$_ENV`; under php-fpm with `clear_env = yes`, pass it through `env[APP_API_TOKEN]` in the pool, or give it to
  `new TokenAuth(token: ...)` yourself.
- **Actor type:** `type` must match the name the sidecar uses; if an actor's `getType()` differs from the short class
  name, set `type` explicitly.
- **Encoded slashes:** Symfony decodes `%2F` before matching. Placeholders under `/actors/` and `/job/` accept slashes
  and the handler decodes actor IDs and job names itself; use literal routes for bindings and subscriptions.
- **Decoded literal segments:** A pub/sub, topic or custom route with spaces or `:` is reached; a name containing `%2F`
  also matches a real `/` (which the handler rejects with `404`), shadowing an app route at that decoded path.
- **Wrong HTTP methods:** Symfony's router runs before `DaprAppHandler`, so a wrong method on a Dapr path returns
  Symfony's `405` rather than the handler's.

### Symfony integrations

Enable optional Symfony component adapters under `dapr.transports` (or instantiate them directly):

- **Messenger (`transports.messenger: true`, requires `symfony/messenger`):** Registers
  `Dapr\Bridge\Symfony\Messenger\DaprPubSubTransportFactory` for `dapr://{pubsub_name}/{topic}` DSNs (or `pubsub_name`
  and `topic` transport options; defaults to `pubsub` and `messages`). `DaprPubSubTransport` is send-only—it publishes
  envelopes via `PubSubHandler::publish()`, while inbound delivery uses Dapr's HTTP callbacks
  (`get()` returns `[]`).
- **PSR-6 Cache (`transports.cache: true`, requires `psr/cache`):** Registers `Dapr\Bridge\Symfony\Cache\DaprCachePool`
  backed by a Dapr state store (default store `statestore`, prefix `cache:`). Scalar/array values work out of the box;
  pass a non-empty `$serializationKey` to HMAC-sign serialized payloads if you cache PHP objects (objects are rejected
  without a signing key). With a key, an entry that lacks the signed envelope is a cache miss. A deferred item reads back from
  `getItem()` until `commit()` sends it, and a later `save()` of the same key replaces it; deferred items not committed
  are lost with the pool, so call `commit()`. Saving an item that has already expired deletes its key, and an invalid key
  throws `InvalidCacheKey` (a `Psr\Cache\InvalidArgumentException`). `clear()` drops deferred items and returns
  `false` because Dapr state stores do not support
  portable prefix enumeration.
- **Distributed Locks (`transports.lock_store: true`, requires `symfony/lock`):** Pass
  `Dapr\Bridge\Symfony\Lock\DaprLockStore` to Symfony's `LockFactory`. The store requests a fixed lease (300 seconds by
  default; pass a positive integer `leaseSeconds` to change it) and measures the local deadline before acquiring.
  `refresh()` caps Symfony's local key lifetime at the remaining lease and does not renew in Dapr. Explicit and
  automatic releases use the original acquisition token; if Dapr does not confirm release, the store stops reporting
  ownership and rejects acquire/refresh on that key until a retry of `release()` succeeds. When composing inside
  Symfony's `CombinedStore`, configure its logger (since `CombinedStore` catches member release exceptions), retain the
  `Key` for explicit release retries, and assign distinct `storeIdentity` values if two members share a component name
  and owner prefix against different backends. To release a serialized `Key` across processes, reconstruct the store with
  the same `storeName`, `owner` and `storeIdentity`. Inside `Concurrent::all()` the lock calls suspend their task, so
  another task may act on the same `Key` meanwhile: while an acquisition waits for the sidecar, a second `save()` of
  that key throws `LockAcquiringException` (not `LockConflictedException`: Symfony's blocking `acquire(true)` retries a
  conflict with `usleep()`, which would stall the scheduler and the acquisition it waits for) and a `delete()` throws
  `LockReleasingException` instead of acting on a key that is not yet held. This holds across store instances with the
  same configuration, and a release that is still pending confirms only its own record: another release or acquisition
  on the same `Key` is not undone by its late reply. A lost response to `lock()` can leave a lock held in Dapr until
  its lease expires.

## Laravel

`Dapr\Bridge\Laravel\DaprServiceProvider` builds `DaprAppHandler` from `config/dapr.php` and registers its routes. It
requires `illuminate/routing`, `illuminate/http` and `symfony/http-foundation`.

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
        'keep_active' => false,                          // true only for one long-running process, see deployment.md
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
        ['name' => '*', 'handler' => App\Dapr\AnyJobHandler::class],      // every job without a handler of its own
    ],
    'invocations' => [                                   // methods other apps call through service invocation
        ['method' => 'orders/{id}', 'handler' => App\Dapr\GetOrder::class, 'http_methods' => ['GET']],
    ],
];
```

On boot the provider registers one route per `DaprAppHandler::routes()` entry, served by invokable
`Dapr\Bridge\Laravel\Controller\DaprCallbackController` (compatible with `php artisan route:cache`), named
`dapr.callback.<n>` (inspect with `php artisan route:list --name=dapr`). The handler is a singleton and callback
handler classes (or container bindings) resolve lazily on first event.

Things to know:

- **No `web` middleware:** Dapr routes are outside the `web` group so `VerifyCsrfToken` does not reject sidecar POSTs
  with `419`. Add custom middleware via `dapr.routes.middleware`, keep routes outside user auth, and set `APP_API_TOKEN`.
  Set `dapr.routes.enabled` to `false` to register `DaprAppHandler::routes()` yourself.
- **Route order & cache:** Routes register during provider boot, before your route files load, so catch-all routes
  cannot shadow them. Re-run `php artisan route:cache` after editing `config/dapr.php`.
- **Actor types, slashes & methods:** Same rules as Symfony above (`type` must match `getType()`, `/actors/` and `/job/`
  placeholders accept `%2F`, use literal routes for bindings/subscriptions, and wrong methods return Laravel's `405`).
- **Config validation:** Invalid config throws `InvalidArgumentException` naming the key on first resolution. Durations
  also accept digit strings from `env()`, such as `env('DAPR_IDLE_TIMEOUT', 3600)`.

## Configuration updates

After `$client->configuration->register()` ([building blocks](building-blocks.md#configuration)), the sidecar POSTs
changes to `/configuration/{store}/{key}`. `Dapr\AppCallback\ConfigurationReceiver` is a standalone PSR-15 handler for
one store; it is not part of `DaprAppHandler::routes()`.

In plain PHP, mount it as `DaprAppHandler`'s fallback so it inherits `APP_API_TOKEN` checks and tracing:

```php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;

$receiver = new ConfigurationReceiver('configstore', static function (ConfigurationUpdate $update) use ($flags): void {
    foreach ($update->items as $key => $item) {
        $flags->set($key, $item->value, $item->version); // $item->metadata when present
    }
    foreach ($update->deletedKeys as $key) {
        $flags->remove($key);
    }
}, fallback: $app, logger: $logger);

$handler = new DaprAppBuilder()->actors([...])->fallback($receiver)->build();
```

In Symfony or Laravel, register a root `POST /configuration/{store}/{key}` route whose `{key}` parameter accepts
slashes (`.*`), convert the request with `Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter`, enforce
`APP_API_TOKEN` with `Dapr\Middleware\Defaults\TokenAuth` (returning `401` on `Dapr\Exceptions\Http\Unauthorized`), and
delegate to `$receiver->handle($psrRequest)`:

```php
// Symfony controller (converter is provided by DaprBundle; register $receiver as a service)
final class ConfigurationController
{
    #[Route('/configuration/configstore/{key}', requirements: ['key' => '.*'], defaults: ['key' => ''], methods: ['POST'])]
    public function __invoke(Request $request, ConfigurationReceiver $receiver, HttpFoundationPsr7Converter $converter): Response
    {
        $psrRequest = $converter->toPsrRequest($request);
        try {
            new TokenAuth()->request($psrRequest);
        } catch (Unauthorized) {
            return new Response('', 401);
        }

        return $converter->toHttpFoundationResponse($receiver->handle($psrRequest));
    }
}
```

In Laravel, register the route in `bootstrap/app.php` inside `withRouting(then: ...)` so it lives at the root path
outside both `web` (CSRF) and `api` (`/api` prefix), and bind `ConfigurationReceiver` as a singleton in a service
provider (`HttpFoundationPsr7Converter` and `TokenAuth` resolve without bindings):

```php
// app/Http/Controllers/ConfigurationController.php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\Defaults\TokenAuth;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfigurationController
{
    public function __construct(
        private ConfigurationReceiver $receiver,
        private HttpFoundationPsr7Converter $converter,
        private TokenAuth $tokenAuth,
    ) {}

    public function __invoke(Request $request): Response
    {
        $psrRequest = $this->converter->toPsrRequest($request);
        try {
            $this->tokenAuth->request($psrRequest);
        } catch (Unauthorized) {
            return new Response('', 401);
        }

        return $this->converter->toHttpFoundationResponse($this->receiver->handle($psrRequest));
    }
}

// bootstrap/app.php (inside withRouting(then: ...))
Route::post('/configuration/configstore/{key?}', ConfigurationController::class)->where('key', '.*');

// app/Providers/AppServiceProvider.php (inside register())
$this->app->singleton(ConfigurationReceiver::class, static fn(Application $app): ConfigurationReceiver =>
    new ConfigurationReceiver('configstore', $app->make(ApplyFlagUpdate::class), logger: $app->make(LoggerInterface::class)));
```

Because `then:` routes load after `routes/web.php`, a `web` route that matches POSTs to that path (such as a
`Route::any()` catch-all) takes precedence and would fail sidecar calls with `419`.

Contract notes:

- **Keys come from the JSON body** (not the URL path, because Dapr 1.19 appends raw keys without escaping `/`, `?`, `#`,
  or `%`). Prefer simple key names without those characters.
- **One update per key:** Changes arrive one key at a time in no guaranteed order, tagged with `$update->subscriptionId`.
- **Deletions:** `deletedKeys` lists keys whose item arrived as `{}` (how Redis reports deletions—because Dapr omits
  empty fields, a Redis key set to `""` also arrives as `{}` and reads back as absent; an item with a present empty
  string value stays in `items`).
- **Delivery & errors:** Returning normally answers `200`, throwing answers `500` (and logs), malformed payloads answer
  `400`, and non-POST methods answer `405`. Delivery is best-effort—re-read current values with `configuration->get()`
  right after `register()` and after restarts, and `unsubscribe()` when shutting down.
