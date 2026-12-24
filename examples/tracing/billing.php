<?php

declare(strict_types=1);

require_once __DIR__ . '/vendor/autoload.php';

use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\ServerRequest;
use OpenTelemetry\API\Globals;

$handler = new DaprAppBuilder()
    ->invocation('charge', static function (): float {
        // A span of your own appears below that of the callback.
        $span = Globals::tracerProvider()->getTracer('billing')->spanBuilder('calculate the price')->startSpan();
        usleep(30_000);
        $span->end();

        return 12.5;
    }, httpMethods: ['POST'])
    ->topic(new Subscription('pubsub', 'orders'), static function (TopicEvent $event): void {
        error_log('received order ' . json_encode($event->event->data));
    })
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
