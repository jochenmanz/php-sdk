<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\ServerRequest;

$handler = new DaprAppBuilder()
    ->topic(
        new Subscription(pubsubname: 'orderpubsub', topic: 'orders', route: '/orders'),
        static function (TopicEvent $event): DeliveryStatus {
            error_log('Subscriber received: ' . json_encode($event->event->data));

            return DeliveryStatus::SUCCESS;
        },
    )
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
