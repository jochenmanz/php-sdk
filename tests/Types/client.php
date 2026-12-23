<?php

declare(strict_types=1);

/**
 * What an app gets from the client, as PHPStan sees it. This file is analyzed (`composer types`), never run.
 */

namespace Dapr\Tests\Types;

use Dapr\Actors\ActorReference;
use Dapr\Client\BindingRequest;
use Dapr\Client\DaprClient;
use Dapr\State\StateItem;
use Dapr\State\StateManager;
use Dapr\Testing\WorkflowInstance;

use function PHPStan\Testing\assertType;

final readonly class Order
{
    public function __construct(
        public string $id,
    ) {}
}

function state(DaprClient $client, StateManager $manager): void
{
    $order = $client->state->get('store', 'key', as: Order::class);
    assertType('Dapr\State\StateItem<Dapr\Tests\Types\Order|null>', $order);
    assertType('Dapr\Tests\Types\Order|null', $order->value);
    assertType('mixed', $client->state->get('store', 'key')->value);
    assertType('array<mixed>|null', $client->state->get('store', 'key', as: 'array')->value);
    assertType('string|null', $client->state->get('store', 'key', as: 'string')->value);
    assertType('int|null', $client->state->get('store', 'key', as: 'int')->value);
    assertType('float|null', $client->state->get('store', 'key', as: 'float')->value);
    assertType('bool|null', $client->state->get('store', 'key', as: 'bool')->value);

    foreach ($client->state->getBulk('store', ['a']) as $item) {
        assertType('Dapr\Tests\Types\Order|null', $item->valueAs(Order::class));
    }
    foreach ($client->state->query('store', [])->results as $result) {
        assertType('Dapr\Tests\Types\Order|null', $result->valueAs(Order::class));
    }

    assertType('Dapr\Tests\Types\Order|null', $manager->get('store', 'key', as: Order::class)->value);
    assertType('int', $manager->get('store', 'key', 0, as: 'int')->value);

    $client->state->save('store', $order, new StateItem('count', 1));
    assertType('Dapr\State\StateItem<int>', $order->withValue(2));
}

function calls(DaprClient $client, ActorReference $actor): void
{
    assertType('mixed', $client->invoke->invoke('app', 'method'));
    assertType('Dapr\Tests\Types\Order|null', $client->invoke->invoke('app', 'method', as: Order::class));
    assertType('Dapr\Tests\Types\Order|null', $client->actor->invoke('GET', $actor, 'method', as: Order::class));
    assertType('Dapr\Tests\Types\Order|null', $client->actor->getState($actor, 'key', Order::class));
    assertType('Dapr\Tests\Types\Order|null', $client->jobs->get('job')?->dataAs(Order::class));
    assertType(
        'Dapr\Tests\Types\Order|null',
        $client->binding->send(new BindingRequest('db', 'get'), as: Order::class)->data,
    );
}

function workflowResults(DaprClient $client, WorkflowInstance $tested): void
{
    $state = $client->workflow->getState('id');
    assertType('Dapr\Tests\Types\Order|null', $state->getInput(Order::class));
    assertType('Dapr\Tests\Types\Order|null', $state->getOutput(Order::class));
    foreach ($client->workflow->getHistory('id') as $event) {
        assertType('Dapr\Tests\Types\Order|null', $event->getInput(Order::class));
        assertType('Dapr\Tests\Types\Order|null', $event->getResult(Order::class));
    }
    assertType('Dapr\Tests\Types\Order|null', $tested->output(Order::class));
}

/** A `StateItem` needs no type argument in a signature. */
function plainItem(StateItem $item): string
{
    return $item->key;
}
