<?php

declare(strict_types=1);

// Published configuration reference: https://github.com/jochenmanz/php-sdk/blob/main/docs/hosting.md#laravel
return [
    // What the SDK uses if the environment has no such variable. `config:cache` keeps the values of the `.env` file here,
    // which Laravel does not read afterwards.
    'environment' => [
        'APP_API_TOKEN' => env('APP_API_TOKEN'),
        'DAPR_API_TOKEN' => env('DAPR_API_TOKEN'),
        'DAPR_HTTP_ENDPOINT' => env('DAPR_HTTP_ENDPOINT'),
        'DAPR_HTTP_PORT' => env('DAPR_HTTP_PORT'),
        'DAPR_GRPC_ENDPOINT' => env('DAPR_GRPC_ENDPOINT'),
        'DAPR_GRPC_PORT' => env('DAPR_GRPC_PORT'),
    ],
    // Outbound client settings: `timeout` in seconds (null for no limit), `retries` for idempotent calls on missing
    // response or 503, and `log_calls` for debug request logging.
    'client' => [
        'timeout' => 60.0,
        'connect_timeout' => 5.0,
        'retries' => 0,
        'log_calls' => false,
    ],
    'routes' => [
        // Registers sidecar callback routes (actors, subscriptions, bindings, jobs, health) outside the `web` group
        // so CSRF verification does not reject sidecar POSTs.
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
        // Keep actors in memory between turns. Enable only when a single long-running process
        // serves the app.
        'keep_active' => false,
        'reentrancy' => ['enabled' => false, 'max_stack_depth' => null],
    ],
    // Handler classes annotated with #[Subscription], or arrays with pubsub_name, topic, handler, ...
    'subscriptions' => [],
    'bindings' => [],
    'jobs' => [],
    // Invoked methods: method path (e.g. 'orders/{id}'), handler, http_methods.
    'invocations' => [],
    // Workflows and activities keyed by name (invokable classes), served by `php artisan dapr:workflows`.
    // A workflow with several versions maps each one to its class, with the current version last.
    'workflows' => [],
    'activities' => [],
];
