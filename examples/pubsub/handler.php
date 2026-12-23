<?php

declare(strict_types=1);

/*
 * The subscription and its handler, shared by the web server (subscriber.php) and the worker (worker.php).
 */

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;

return new DaprAppBuilder()
    ->topic(
        new Subscription(pubsubName: 'orderpubsub', topic: 'orders', route: '/orders'),
        static function (TopicEvent $event): DeliveryStatus {
            error_log('Subscriber received: ' . json_encode($event->event->data));

            return DeliveryStatus::Success;
        },
    )
    ->build();
