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
    $isFirst = !str_contains((string) file_get_contents((string) getenv('SEEN')), $name);
    file_put_contents((string) getenv('SEEN'), "{$name}\n", FILE_APPEND);
    if ($name === 'restart' && $isFirst) {
        define('IS_GONE', true);
    }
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
$response = $handler->handle(ServerRequest::fromGlobals());
if (defined('IS_GONE')) {
    http_response_code(502); // as the proxy in front of an app that has just gone
    exit();
}
new SapiEmitter()->emit($response);
