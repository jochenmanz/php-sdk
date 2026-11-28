# Hosting the app callbacks

The Dapr sidecar calls your app for actor invocations, actor config, health, pub/sub discovery and delivery, input
bindings and scheduled jobs. `Dapr\AppCallback\DaprAppHandler` answers all of them. It is a PSR-15
`RequestHandlerInterface`, so any host that can turn its request into a PSR-7 `ServerRequestInterface` can mount it.
It needs no container, router or framework.

Unexpected callback exceptions produce HTTP `500` with error code `ERR_CALLBACK_FAILED` and message
`Callback failed`. The handler logs the original exception through the configured logger. Callback JSON error
responses replace invalid UTF-8 with the Unicode replacement character.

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
The [Symfony example](../examples/symfony/README.md) shows a full kernel and a disposable local sidecar.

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
Exclude actor and actor-state classes from a broad service import. The SDK constructs them with runtime arguments
and resolves their other dependencies from the container.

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
    // The injected DaprClient: seconds for a whole call, the connection, and retries of idempotent calls.
    'client' => ['timeout' => 10, 'connect_timeout' => 2, 'retries' => 3, 'log_calls' => true],
    'actor_proxies' => [App\Actors\CounterInterface::class],   // generated by `php artisan dapr:proxies`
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

## Configuration updates

After `$client->configuration->register()` ([building blocks](building-blocks.md#configuration)), the sidecar POSTs
every change of a subscribed key to `/configuration/{store}/{key}` on the app. `Dapr\AppCallback\ConfigurationReceiver`
serves these calls for one store. It is a PSR-15 handler that you mount yourself; the route table of
`DaprAppHandler` and the Symfony and Laravel route loaders do not include it.

```php
use Dapr\AppCallback\ConfigurationReceiver;
use Dapr\AppCallback\ConfigurationUpdate;

$receiver = new ConfigurationReceiver('configstore', static function (ConfigurationUpdate $update) use ($flags): void {
    foreach ($update->items as $key => $item) {
        $flags->set($key, $item->value, $item->version);   // $item->metadata when the store sends it
    }
    foreach ($update->deletedKeys as $key) {
        $flags->remove($key);
    }
}, fallback: $app, logger: $logger);

$handler = new DaprAppBuilder()->actors([...])->fallback($receiver)->build();
```

As the fallback of `DaprAppHandler`, the receiver gets every request the handler does not own, and passes the ones
that are not its store's updates to its own `fallback` (your routes, or the receiver of another store), or answers
`404`. The handler's `APP_API_TOKEN` check and tracing then cover it as well.

In Symfony or Laravel, add a route for the store's prefix that takes the rest of the path, slashes included. A route of
your app does not get the handler's token check, so check the `dapr-api-token` header yourself when `APP_API_TOKEN` is
set; `Dapr\Middleware\Defaults\TokenAuth` does exactly that:

```php
// Symfony: a controller; the converter is a service of the bundle, and $receiver a service you define
use Dapr\Bridge\HttpFoundation\HttpFoundationPsr7Converter;
use Dapr\Exceptions\Http\Unauthorized;
use Dapr\Middleware\Defaults\TokenAuth;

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
```

In Laravel, the sidecar calls the root path, so the route belongs in neither `routes/web.php`, whose `web` group
refuses the POST with its CSRF check, nor `routes/api.php`, whose routes live under `/api`. Register it in the `then`
callback of `withRouting()` in `bootstrap/app.php`, which adds routes outside both groups, and bind the receiver in a
service provider. The converter and `TokenAuth` need no binding.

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

// bootstrap/app.php
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        then: static function (): void {
            Route::post('/configuration/configstore/{key?}', ConfigurationController::class)->where('key', '.*');
        },
    )
    // ...
    ->create();

// app/Providers/AppServiceProvider.php, in register()
$this->app->singleton(ConfigurationReceiver::class, static fn(Application $app): ConfigurationReceiver =>
    new ConfigurationReceiver('configstore', $app->make(ApplyFlagUpdate::class), logger: $app->make(LoggerInterface::class)));
```

The `then` routes load after `routes/web.php`, so a `web` route that also matches a POST to that path, such as an
`any()` catch-all, takes it first.

Things to know:

- **Keys come from the body.** Dapr 1.19 appends the raw key to the path: a key with `/` adds path segments, a key with
  `?` starts a query string and `#` and everything after it are lost, and a key that is not a valid URL escape (such as
  `a%zz`) is never delivered. The receiver reads every key from the JSON body and never from the path. Prefer keys
  without `/`, `?`, `#` and `%`.
- **One update per changed key.** Changes arrive one key at a time, in no guaranteed order, and every subscription
  that covers a key gets its own update. `$update->subscriptionId` names the registration; route by it when one app
  registers several subscriptions.
- **Deletions.** `deletedKeys` lists the keys whose item arrived as an empty JSON object, which is what the Redis store
  sends for a deleted key. Dapr omits empty fields, so with Redis a key set to an empty value arrives the same way, and
  a read of it answers that it does not exist. An item with a present empty string value stays in `items`.
- **At most once.** The receiver answers `200` once your callback returned and `500` when it threw (it logs the
  exception). In the tested Dapr 1.19 and Redis setup, the sidecar logs a `500` and does not deliver that change
  again; the subscription stays active. Whether a change is delivered or repeated depends on the sidecar and the
  configuration store, so read the current values with `get()` after a restart or when you need certainty. A change
  made at once after `register()` returned was once not delivered in testing, so read the current values after
  registering as well.
- **Malformed calls.** A body that is not `{"id": "...", "items": {...}}` gets `400` and your callback is not called.
  Another method gets `405`.
- **Cleanup.** A subscription lasts until `unsubscribe($store, $id)` ends it or the sidecar restarts. Keep the ID, or
  unsubscribe in a `finally` block: a subscription whose ID is lost keeps calling the app.
