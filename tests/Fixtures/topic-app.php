<?php

declare(strict_types=1);

/*
 * App that handles events passed on by a topic worker; `TopicWorkerTest` runs it on PHP's built-in web server.
 */

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../../vendor/autoload.php';

$handler = new DaprAppBuilder()->topic(new Subscription('pubsub', 'orders'), static function (TopicEvent $event): void {
    file_put_contents((string) getenv('SEEN'), PHP_SAPI . " {$event->event->id}\n", FILE_APPEND);
    if ($event->event->id === 'fail') {
        throw new RuntimeException('handler failed');
    }
})->build();
new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
