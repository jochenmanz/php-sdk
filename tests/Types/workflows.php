<?php

declare(strict_types=1);

/**
 * What a workflow gets from its steps, as PHPStan sees it. This file is analyzed (`composer types`), never run.
 */

namespace Dapr\Tests\Types;

use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;

use function PHPStan\Testing\assertType;

/** A helper that waits needs no `yield`, and no generator type. */
function load(WorkflowContext $ctx, string $id): Order
{
    return $ctx->callActivity('Load', $id, as: Order::class)->await() ?? new Order($id);
}

/** EXPERIMENT: a workflow on a fiber. */
function fiberWorkflows(WorkflowContext $ctx, Registry $registry, WorkflowTester $tester): void
{
    $checkout = static function (WorkflowContext $ctx, array $order): Order {
        assertType('Dapr\Tests\Types\Order|null', $ctx->callActivity('Load', as: Order::class)->await());
        assertType('string|null', $ctx->callChildWorkflow('Ship', as: 'string')->await());
        assertType('mixed', $ctx->callActivity('Load')->await());
        assertType('null', $ctx->createTimer(5)->await());

        $event = $ctx->waitForExternalEvent('approved', as: Order::class);
        $orders = $ctx->whenAll(['a' => $ctx->callActivity('Load', as: Order::class), 'b' => $event])->await();
        assertType('array<string, Dapr\Tests\Types\Order|null>', $orders);
        $winner = $ctx->whenAny([$event, $ctx->createTimer(5)])->await();
        assertType('Dapr\Tests\Types\Order|null', $winner->getResult());

        return load($ctx, 'x');
    };
    assertType('Dapr\Tests\Types\Order', $checkout($ctx, []));
    assertType('Dapr\Tests\Types\Order', load($ctx, 'x'));
    $registry->workflow('Checkout', $checkout);
    $tester->fakeWorkflow('Checkout', $checkout);

    /** @phpstan-ignore return.type (the wrong return type of a workflow is an error now) */
    $registry->workflow('Wrong', static fn(WorkflowContext $ctx): int => $ctx->callActivity('Name', as: 'string')->await());
}

function workflows(Registry $registry, WorkflowTester $tester): void
{
    $checkout = static function (WorkflowContext $ctx, array $order): \Generator {
        assertType('mixed', yield $ctx->callActivity('Load', $order));

        assertType(
            'Dapr\Tests\Types\Order|null',
            yield from $ctx->callActivity('Load', as: Order::class)->yielded(),
        );
        assertType('string|null', yield from $ctx->callChildWorkflow('Ship', as: 'string')->yielded());
        assertType('mixed', yield from $ctx->callActivity('Load')->yielded());
        assertType('null', yield from $ctx->createTimer(5)->yielded());

        $event = $ctx->waitForExternalEvent('approved', as: Order::class);
        yield $event;
        assertType('Dapr\Tests\Types\Order|null', $event->getResult());

        $orders = yield from $ctx
            ->whenAll(['a' => $ctx->callActivity('Load', as: Order::class), 'b' => $event])
            ->yielded();
        assertType('array<string, Dapr\Tests\Types\Order|null>', $orders);

        $all = $ctx->whenAll(array_map(static fn(mixed $id) => $ctx->callActivity('Load', $id, as: 'int'), $order));
        assertType('array<int|null>', yield from $all->yielded());
        $both = yield from $ctx->whenAll([$event, $event])->yielded();
        assertType('list<Dapr\Tests\Types\Order|null>', $both);

        $winner = yield from $ctx->whenAny([$event, $ctx->createTimer(5)])->yielded();
        assertType('Dapr\Tests\Types\Order|null', $winner->getResult());

        return $orders;
    };
    $load = static function (ActivityContext $ctx, array $input): Order {
        assertType('Dapr\Tests\Types\Order|null', $ctx->getInput(Order::class));

        return new Order('1');
    };

    $registry
        ->workflow('Checkout', $checkout)
        ->workflow('NoInput', static fn(WorkflowContext $ctx): string => $ctx->getInstanceId())
        ->versionedWorkflow('Versions', ['' => $checkout, 'v2' => Order::class])
        ->activity('Load', $load);
    $tester->fakeActivity('Load', $load)->fakeWorkflow('Checkout', $checkout);

    /** @phpstan-ignore argument.type (an activity gets no WorkflowContext) */
    $registry->activity('Wrong', static fn(WorkflowContext $ctx): string => $ctx->getInstanceId());
    /** @phpstan-ignore argument.type (the input is decoded JSON) */
    $registry->activity('Wrong', static fn(ActivityContext $ctx, Order $order): string => $order->id);
    /** @phpstan-ignore argument.type (a workflow gets no ActivityContext) */
    $registry->versionedWorkflow('Wrong', ['v1' => static fn(ActivityContext $ctx): string => 'x']);
}
