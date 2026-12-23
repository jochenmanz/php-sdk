<?php

declare(strict_types=1);

/**
 * Which callbacks and settings an app may register, as PHPStan sees it. This file is analyzed (`composer types`), never run.
 */

namespace Dapr\Tests\Types;

use Dapr\Actors\AbstractActor;
use Dapr\AppCallback\BindingEvent;
use Dapr\AppCallback\DaprAppBuilder;
use Dapr\AppCallback\DeliveryStatus;
use Dapr\AppCallback\InvocationEvent;
use Dapr\AppCallback\JobEvent;
use Dapr\AppCallback\TopicEvent;
use Dapr\Client\DaprClient;
use Dapr\Middleware\Defaults\Tracing;
use Dapr\Middleware\HttpMiddlewareConfiguration;
use Dapr\PubSub\Subscription;

use function PHPStan\Testing\assertType;

final class Counter extends AbstractActor
{
    public function name(): string
    {
        assertType('string', $this->getId());

        return $this->getId();
    }
}

function callbacks(DaprAppBuilder $app, Subscription $orders): void
{
    $app
        ->topic($orders, static fn(TopicEvent $event): DeliveryStatus => DeliveryStatus::Success)
        ->topic($orders, static function (TopicEvent $event): void {
            assertType('Dapr\Tests\Types\Order', $event->dataAs(Order::class));
        })
        ->topic($orders, 'service.id')
        ->topic($orders)
        ->binding('cron', static function (BindingEvent $event): void {})
        ->binding('queue', static fn(BindingEvent $event): array => ['name' => $event->name])
        ->invocation('total', static fn(InvocationEvent $event): Order => $event->dataAs(Order::class))
        ->job('report', static function (JobEvent $event): void {})
        ->anyJob(static fn(JobEvent $event): bool => true)
        ->actors(['Counter' => Counter::class])
        ->middleware(new HttpMiddlewareConfiguration([new Tracing()]));

    /** @phpstan-ignore argument.type (a topic handler gets a TopicEvent) */
    $app->topic($orders, static fn(JobEvent $event): null => null);
    /** @phpstan-ignore argument.type (a topic handler returns a DeliveryStatus) */
    $app->topic($orders, static fn(TopicEvent $event): bool => true);
    /** @phpstan-ignore argument.type (a job handler gets a JobEvent) */
    $app->job('report', static fn(Order $order): string => $order->id);
    /** @phpstan-ignore argument.type (an order is no actor) */
    $app->actors(['Order' => Order::class]);
    /** @phpstan-ignore argument.type (an order is no middleware) */
    $app->middleware(new HttpMiddlewareConfiguration([new Order('1')]));
}

function arrays(DaprClient $client): void
{
    assertType('array<string, string>|null', $client->secret->get('vault', 'db'));
    assertType('array<string, array<string, string>>', $client->secret->getBulk('vault'));
    assertType('array<string, Dapr\Client\ConfigurationItem>', $client->configuration->get('config'));
    assertType('list<Dapr\Client\RegisteredActor>', $client->metadata->get()->actors);

    $client->pubsub->publish('pubsub', 'orders', new Order('1'), ['ttlInSeconds' => 60, 'rawPayload' => true]);
    /** @phpstan-ignore argument.type (metadata holds scalars) */
    $client->pubsub->publish('pubsub', 'orders', new Order('1'), ['ttlInSeconds' => [60]]);
}
