<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $configurator): void {
    $configurator->extension('dapr', [
        'http_port' => '%env(DAPR_HTTP_PORT)%',
        'log_level' => 'debug',
        'actors' => [
            ['class' => App\Actor\DemoActor::class],
        ],
        'pubsub' => [
            'default' => 'pubsub',
        ],
        'subscriptions' => [
            [
                'pubsub_name' => 'pubsub',
                'topic' => 'orders',
                'route' => '/dapr/demo/pubsub/orders',
            ],
        ],
    ]);
};
