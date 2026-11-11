<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $configurator): void {
    $configurator->extension('dapr', [
        'http_port' => '%env(DAPR_HTTP_PORT)%',
        'log_level' => 'debug',
        'actors' => [
            // The Dapr type defaults to the short class name, which is what DemoActor::getType() returns
            ['class' => App\Actor\DemoActor::class],
        ],
        'actors_config' => [
            'idle_timeout' => 3600,
            'reentrancy' => ['enabled' => true, 'max_stack_depth' => 8],
        ],
        'pubsub' => [
            'default' => 'pubsub',
        ],
        'subscriptions' => [
            // No handler: the subscription is only declared, and DaprDemoController serves its route.
            [
                'pubsub_name' => 'pubsub',
                'topic' => 'orders',
                'route' => '/dapr/demo/pubsub/orders',
            ],
        ],
    ]);
};
