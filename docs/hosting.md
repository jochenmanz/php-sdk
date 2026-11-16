# Hosting the app callbacks

The Dapr sidecar calls your app for actor invocations, actor config, health, pub/sub discovery and delivery, input
bindings and scheduled jobs. `Dapr\AppCallback\DaprAppHandler` answers all of them. It is a PSR-15
`RequestHandlerInterface`, so any host that can turn its request into a PSR-7 `ServerRequestInterface` can mount it.
It needs no container, router or framework.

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
