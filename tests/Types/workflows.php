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

/** A helper of a workflow waits like any function, and has its own return type. */
function load(WorkflowContext $ctx, string $id): Order
{
    return $ctx->callActivity('Load', $id, as: Order::class)->await() ?? new Order($id);
}

function workflows(Registry $registry, WorkflowTester $tester): void
{
    $checkout = static function (WorkflowContext $ctx, array $order): Order {
        assertType('mixed', $ctx->callActivity('Load', $order)->await());

        assertType(
            'Dapr\Tests\Types\Order|null',
            $ctx->callActivity('Load', as: Order::class)->await(),
        );
        assertType('string|null', $ctx->callChildWorkflow('Ship', as: 'string')->await());
        assertType('mixed', $ctx->callActivity('Load')->await());
        assertType('null', $ctx->createTimer(5)->await());

        $event = $ctx->waitForExternalEvent('approved', as: Order::class);
        $event->await();
        assertType('Dapr\Tests\Types\Order|null', $event->getResult());

        $orders = $ctx
            ->whenAll(['a' => $ctx->callActivity('Load', as: Order::class), 'b' => $event])
            ->await();
        assertType('array<string, Dapr\Tests\Types\Order|null>', $orders);

        $all = $ctx->whenAll(array_map(static fn(mixed $id) => $ctx->callActivity('Load', $id, as: 'int'), $order));
        assertType('array<int|null>', $all->await());
        $both = $ctx->whenAll([$event, $event])->await();
        assertType('list<Dapr\Tests\Types\Order|null>', $both);

        $winner = $ctx->whenAny([$event, $ctx->createTimer(5)])->await();
        assertType('Dapr\Tests\Types\Order|null', $winner->getResult());

        return load($ctx, 'x');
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

    /** @phpstan-ignore return.type (the return type of a workflow must be right) */
    $registry->workflow('Wrong', static fn(WorkflowContext $ctx): int => $ctx->callActivity('Name', as: 'string')->await());
    /** @phpstan-ignore argument.type (an activity gets no WorkflowContext) */
    $registry->activity('Wrong', static fn(WorkflowContext $ctx): string => $ctx->getInstanceId());
    /** @phpstan-ignore argument.type (the input is decoded JSON) */
    $registry->activity('Wrong', static fn(ActivityContext $ctx, Order $order): string => $order->id);
    /** @phpstan-ignore argument.type (a workflow gets no ActivityContext) */
    $registry->versionedWorkflow('Wrong', ['v1' => static fn(ActivityContext $ctx): string => 'x']);
}
