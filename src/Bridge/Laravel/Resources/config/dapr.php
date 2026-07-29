<?php

declare(strict_types=1);

return [
    'http_port' => env('DAPR_HTTP_PORT', '3500'),
    'grpc_port' => env('DAPR_GRPC_PORT', '50001'),
    'log_level' => env('DAPR_LOG_LEVEL', 'warning'),
    'pubsub' => [
        'default' => env('DAPR_PUBSUB_NAME', 'pubsub'),
    ],
    'state' => [
        'default_store' => env('DAPR_STATE_STORE', null),
    ],
    'actors' => [
        // ['class' => App\Actors\MyActor::class, 'type' => 'my-actor'],
    ],
    'subscripptions' => [
        // ['pubsub_name' => 'pubsub', 'topic' => 'orders', 'route' => '/api/orders/handle'],
    ],
    'actors_config' => [
        'idle_timeout' => null,
        'scan_interval' => null,
        'drain_timeout' => null,
        'drain_enabled' => null,
        'reminders_storage_partitions' => null,
        'cache_class' => Dapr\Actors\Internal\Caches\FileCache::class,
        'reentrant_config' => null,
    ],
];
