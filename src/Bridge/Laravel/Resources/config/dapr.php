<?php

declare(strict_types=1);

// Published configuration reference: https://github.com/jochenmanz/php-sdk/blob/main/docs/hosting.md#laravel
return [
    // Port of a sidecar on localhost. Leave null to find it as every Dapr SDK does: `DAPR_HTTP_ENDPOINT`, then
    // `DAPR_HTTP_PORT`, then 3500.
    'http_port' => null,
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
    'routes' => [
        // Registers the routes that the sidecar calls (actors, subscriptions, bindings, jobs, health). They are
        // outside the `web` group on purpose: its CSRF check would refuse the sidecar's POSTs.
        'enabled' => true,
        'middleware' => [],
    ],
    'actors' => [],
    'actor_proxies' => [],
    'actor_proxy_cache_dir' => null,
    'actors_config' => [
        // Integer seconds or an ISO 8601 duration such as 'PT30S'; months and years are rejected.
        'idle_timeout' => null,
        'scan_interval' => null,
        'drain_timeout' => null,
        'drain_enabled' => null,
        'reminders_storage_partitions' => null,
        'cache_class' => Dapr\Actors\Cache\MemoryCache::class,
        // Keeps actors in memory between calls. Only when one long-running PHP process serves the app.
        'keep_active' => false,
        'reentrancy' => ['enabled' => false, 'max_stack_depth' => null],
    ],
    // Handler classes that carry the #[Subscription] attribute, or arrays with pubsub_name, topic, handler, ...
    'subscriptions' => [],
    'bindings' => [],
    'jobs' => [],
    // Methods other apps invoke: method (a path such as 'orders/{id}'), handler, http_methods.
    'invocations' => [],
    // Workflows and their activities by name, as invokable classes; `php artisan dapr:workflows` serves them.
    'workflows' => [],
    'activities' => [],
];
