<?php

declare(strict_types=1);

/*
 * The workflows of `workflow-app.php`; `DispatchingWorkerTest` also runs them without a web server.
 */

use Dapr\Workflow\Registry;
use Dapr\Workflow\WorkflowContext;

return new Registry()
    ->activity('Where', static fn(): string => PHP_SAPI)
    ->workflow('Order', static function (WorkflowContext $context, int $order): string {
        $receipt = $context->callActivity('Charge', $order, as: 'string')->await();
        try {
            $context->createTimer(5)->await();

            return "{$receipt} for {$order}";
        } finally {
            $context->callActivity('Unlock', $order)->await();
        }
    })
    ->workflow('WrongWait', static function (WorkflowContext $context): string {
        try {
            new Fiber(static fn(): mixed => $context->callActivity('Charge')->await())->start();
        } catch (LogicException) {
        }

        return 'wrong result';
    })
    ->workflow('Endless', static function (WorkflowContext $context): void {
        $step = static function () use ($context): void {
            try {
                $context->callActivity('Work')->await();
            } finally {
                while ($context->callActivity('IsClean', str_repeat('x', 2_000) . microtime())->await() !== true) {
                }
            }
        };
        while (true) {
            try {
                $step();

                return;
            } catch (Throwable) {
            }
        }
    });
