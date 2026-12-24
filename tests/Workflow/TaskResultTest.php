<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use ArrayObject;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * A task gets one outcome and keeps it.
 */
final class TaskResultTest extends TestCase
{
    public function testAResultIsThereOnlyAfterTheTaskHasEndedAndCanBeReadAgain(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $task = $ctx->callActivity('Work');
            $seen[] = [$task->isCompleted(), $task->isFailed()];
            try {
                $task->getResult();
            } catch (LogicException) {
                $seen[] = 'no result yet';
            }
            $seen[] = [$task->await(), $task->await(), $task->getResult(), $task->isCompleted(), $task->isFailed()];
            $ctx->callActivity('Next')->await();
        });

        $h->turn();
        self::assertSame([[false, false], 'no result yet'], $h->observed());
        self::assertSame([2], array_keys($h->turn([ReplayHarness::completed(1, 'r')])->actions));
        self::assertSame(['r', 'r', 'r', true, false], $h->observed()[2]);
        $h->assertReplayStable();
    }

    public function testEveryAccessToAFailedTaskThrowsTheSameFailure(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx, mixed $_, ArrayObject $seen): void {
            $task = $ctx->callActivity('Work');
            $caught = [];
            foreach ([$task->await(...), $task->await(...), $task->getResult(...)] as $access) {
                try {
                    $access();
                } catch (TaskFailedException $failure) {
                    $caught[] = $failure === $task->getException();
                }
            }
            $seen[] = [$caught, $task->isCompleted(), $task->isFailed()];
        });

        $h->turn();
        $h->turn([ReplayHarness::failed(1)]);

        self::assertSame([[[true, true, true], true, true]], $h->observed());
        $h->assertReplayStable();
    }
}
