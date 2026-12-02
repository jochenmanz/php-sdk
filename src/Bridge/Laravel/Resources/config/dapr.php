<?php

declare(strict_types=1);

return [
    // Port of a sidecar on localhost. Leave null to find it as every Dapr SDK does: `DAPR_HTTP_ENDPOINT`, then
    // `DAPR_HTTP_PORT`, then 3500.
    'http_port' => null,
    'grpc_port' => env('DAPR_GRPC_PORT', '50001'),
    'log_level' => env('DAPR_LOG_LEVEL', 'warning'),
    // How the client reaches the sidecar. `timeout` is in seconds for a whole call (null for no limit); `retries`
    // repeats idempotent calls that got no response or a 503; `log_calls` logs every call at debug level.
    'client' => [
        'timeout' => 60.0,
        'connect_timeout' => 5.0,
        'retries' => 0,
        'log_calls' => false,
    ],
    'pubsub' => [
        'default' => env('DAPR_PUBSUB_NAME', 'pubsub'),
    ],
    'state' => [
        'default_store' => env('DAPR_STATE_STORE', null),
    ],
    'routes' => [
        // Registers the routes that the sidecar calls (actors, subscriptions, bindings, jobs, health). They are
        // outside the `web` group on purpose: its CSRF check would refuse the sidecar's POSTs.
        'enabled' => true,
        // Middleware for those routes, for example ['throttle:api'].
        'middleware' => [],
    ],
    'actors' => [
        // ['class' => App\Actors\MyActor::class, 'type' => 'my-actor'], // `type` defaults to the short class name
    ],
    // Actor interfaces you call through ActorProxy. `php artisan dapr:proxies` (part of `php artisan optimize`) writes
    // their proxy classes ahead of time; others are written on first use.
    'actor_proxies' => [
        // App\Actors\CounterInterface::class,
    ],
    // Where the generated proxy classes live; defaults to storage/framework/cache/dapr-proxies.
    'actor_proxy_cache_dir' => null,
    'actors_config' => [
        // Integer seconds or an ISO 8601 duration such as 'PT30S'; months and years are rejected.
        'idle_timeout' => null,
        'scan_interval' => null,
        'drain_timeout' => null,
        'drain_enabled' => null,
        'reminders_storage_partitions' => null,
        'cache_class' => Dapr\Actors\Cache\MemoryCache::class,
        // ['enabled' => true, 'max_stack_depth' => 8]; it replaces `reentrant_config`.
        'reentrancy' => ['enabled' => false, 'max_stack_depth' => null],
    ],
    'subscriptions' => [
        // [
        //     'pubsub_name' => 'pubsub',
        //     'topic' => 'orders',
        //     'handler' => App\Dapr\OrderHandler::class,  // a TopicHandler the container builds; omit it to only declare the topic
        //     'route' => '/orders',                       // defaults to /dapr/pubsub/{pubsub_name}/{topic}
        //     'metadata' => ['rawPayload' => true],
        //     'dead_letter_topic' => 'orders-dead',
        //     'bulk' => ['enabled' => true, 'max_messages_count' => 10, 'max_await_duration_ms' => 500],
        // ],
    ],
    'bindings' => [
        // ['name' => 'cron', 'handler' => App\Dapr\CronHandler::class, 'route' => '/cron'], // an InputBindingHandler
    ],
    'jobs' => [
        // ['name' => 'nightly-report', 'handler' => App\Dapr\ReportHandler::class], // a JobHandler
        // ['name' => '*', 'handler' => App\Dapr\AnyJobHandler::class],              // every job without a handler of its own
    ],
];
