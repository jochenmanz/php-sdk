<?php

declare(strict_types=1);

/*
 * App for a worker command with `--dispatch`; `WorkerCommandTest` runs it on PHP's built-in web server. It writes down what it
 * has served.
 */

use Dapr\Actors\Actor;
use Dapr\Actors\Attributes\ActorInterface;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\Subscription;
use Dapr\Workflow\Registry;
use GuzzleHttp\Psr7\ServerRequest;

require __DIR__ . '/../../vendor/autoload.php';

function served(string $name): void
{
    file_put_contents((string) getenv('SEEN'), "{$name}\n", FILE_APPEND);
}

#[ActorInterface]
interface ServingActor
{
    public function serve(string $name): void;
}

final class ServingActorHost extends Actor implements ServingActor
{
    #[\Override]
    public function serve(string $name): void
    {
        served($name);
    }
}

$handler = new DaprAppBuilder()
    ->actors(['Customer' => ServingActorHost::class])
    ->topic(new Subscription('pubsub', 'orders'), static fn(TopicEvent $event) => served($event->event->id))
    ->workflows(new Registry()->activity('Serve', static fn(mixed $context, string $name) => served($name)))
    ->build();
new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
