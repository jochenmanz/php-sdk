<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Dapr\Actors\AbstractActor;
use Dapr\Actors\ActorState;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\SapiEmitter;
use Dapr\AppCallback\TopicEvent;
use Dapr\PubSub\BulkSubscribe;
use Dapr\PubSub\Subscription;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class CounterState extends ActorState
{
    public int $count = 0;
}

#[\Dapr\Actors\Attributes\ActorInterface]
interface CounterApi
{
    public function increment(): int;
}

class Counter extends AbstractActor implements CounterApi
{
    public function __construct(
        string $id,
        private readonly CounterState $state,
    ) {
        parent::__construct($id);
    }

    public function getType(): string
    {
        return 'Counter';
    }

    public function increment(): int
    {
        return ++$this->state->count;
    }
}

$onOrder = static function (TopicEvent $event): DeliveryStatus {
    error_log("order {$event->event->id}: " . json_encode($event->event->data));

    return DeliveryStatus::Success;
};

$app = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$status, $body] = match ($request->getMethod() . ' ' . $request->getUri()->getPath()) {
            'GET /' => [200, '{"status":"ok"}'],
            default => [404, '{"errorCode":"ERR_NOT_FOUND","message":"No such route"}'],
        };

        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }
};

$handler = new DaprAppBuilder()
    ->actors(['Counter' => Counter::class])
    ->topic(new Subscription('pubsub', 'orders'), $onOrder)
    ->topic(new Subscription('pubsub', 'orders-bulk', bulkSubscribe: new BulkSubscribe(10, 500)), $onOrder)
    ->binding('cron', static function (BindingEvent $event): void {
        error_log('cron fired');
    })
    ->job('nightly-report', static function (JobEvent $job): void {
        error_log("job {$job->name}: {$job->body}");
    })
    ->fallback($app)
    ->build();

new SapiEmitter()->emit($handler->handle(ServerRequest::fromGlobals()));
