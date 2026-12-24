<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Tests\Mocks\ReplayHarness;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\WorkflowContext;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * A turn ends while the workflow waits inside a `try`. PHP then runs the `finally` block, long before the workflow leaves it.
 */
final class WaitingInFinallyTest extends TestCase
{
    public function testTheBlockRunsAtTheEndOfTheTurnButOnlyTheRealRunIsRecorded(): void
    {
        $log = [];
        $h = new ReplayHarness(static function (WorkflowContext $ctx) use (&$log): mixed {
            $ctx->setCustomStatus('working');
            try {
                return $ctx->callActivity('Work')->await();
            } finally {
                $ctx->setCustomStatus('cleaning');
                $ctx->scheduleNewWorkflow('Audit');
                $unlocked = $ctx->callActivity('Unlock')->await();
                $log[] = [$unlocked, $ctx->isReplaying()];
            }
        });

        $waiting = $h->turn();
        self::assertSame([[null, true]], $log, 'without a result, and as a replay, so that isReplaying() guards logs');
        self::assertSame(['Work'], array_column($waiting->actions, 'name'));
        self::assertSame('working', $waiting->customStatus);

        $cleaning = $h->turn([ReplayHarness::completed(1, 'done')]);
        self::assertSame(['Audit', 'Unlock'], array_column($cleaning->actions, 'name'));
        self::assertSame('cleaning', $cleaning->customStatus);

        $log = [];
        $end = $h->turn([ReplayHarness::completed(3, 'free')]);
        self::assertSame([['free', false]], $log);
        self::assertInstanceOf(CompleteOrchestration::class, $end->actions[4]);
        self::assertSame('done', $end->actions[4]->result);
    }

    /**
     * @return array<string, array{Closure(WorkflowContext): mixed}> each waits for the activity Work and then cleans up badly
     */
    public static function badBlocks(): array
    {
        return [
            'polls until an activity agrees' => [static function (WorkflowContext $ctx): void {
                try {
                    $ctx->callActivity('Work')->await();
                } finally {
                    while ($ctx->callActivity('IsClean')->await() !== true) {
                    }
                }
            }],
            'releases a long list and catches each error' => [static function (WorkflowContext $ctx): void {
                try {
                    $ctx->callActivity('Work')->await();
                } finally {
                    for ($i = 0; $i < 5_000; $i++) {
                        try {
                            $ctx->callActivity('Release', $i)->await();
                        } catch (Throwable) {
                        }
                    }
                }
            }],
            'uses the result, and the workflow catches the error' => [static function (WorkflowContext $ctx): void {
                try {
                    try {
                        $ctx->callActivity('Work')->await();
                    } finally {
                        $ctx->callActivity('Report')->await()->send();
                    }
                } catch (Throwable) {
                    $ctx->callActivity('Alarm')->await();
                }
            }],
            'waits in another fiber' => [static function (WorkflowContext $ctx): void {
                try {
                    $ctx->callActivity('Work')->await();
                } finally {
                    new Fiber(static fn(): mixed => $ctx->callActivity('Unlock')->await())->start();
                }
            }],
        ];
    }

    /**
     * @param Closure(WorkflowContext): mixed $workflow
     */
    #[DataProvider('badBlocks')]
    public function testABadBlockCannotChangeTheTurn(Closure $workflow): void
    {
        $turn = new OrchestrationExecutor('order-1')->execute($workflow, null);

        self::assertSame(['Work'], array_column($turn->actions, 'name'));
    }

    public function testAnErrorInTheBlockCountsOnlyWhenTheWorkflowLeavesIt(): void
    {
        $h = new ReplayHarness(static function (WorkflowContext $ctx): void {
            try {
                $ctx->callActivity('Work')->await();
            } finally {
                throw new RuntimeException('cleanup failed');
            }
        });
        self::assertSame(['Work'], array_column($h->turn()->actions, 'name'));

        $this->expectExceptionObject(new RuntimeException('cleanup failed'));
        $h->turn([ReplayHarness::completed(1)]);
    }

    /**
     * Otherwise it would run during a later garbage collection, in the middle of unrelated code.
     */
    public function testTheBlockRunsBeforeTheTurnEndsAlsoWhenTheWorkflowHoldsItsOwnFiber(): void
    {
        $log = [];
        new OrchestrationExecutor('order-1')->execute(static function (WorkflowContext $ctx) use (&$log): void {
            $me = Fiber::getCurrent();
            try {
                $ctx->callActivity('Work')->await();
            } finally {
                $log[] = $me?->isRunning();
            }
        }, null);

        self::assertSame([true], $log);
    }

    /**
     * A failed turn has starts to save, and the `finally` block must not add to them.
     */
    public function testABlockThatRunsBecauseTheTurnFailedStartsNothing(): void
    {
        $executor = new OrchestrationExecutor('order-1');
        $workflow = static function (WorkflowContext $ctx): void {
            $ctx->scheduleNewWorkflow('Real');
            try {
                Fiber::suspend();
            } catch (Throwable) {
                try {
                    $ctx->callActivity('Work')->await();
                } finally {
                    $ctx->scheduleNewWorkflow('Unreal');
                }
            }
        };
        try {
            $executor->execute($workflow, null);
            self::fail('The turn must fail.');
        } catch (\LogicException $failure) {
            $answer = $executor->failed($failure);
        }

        self::assertSame(['Real'], array_filter(array_map(static fn(object $action): ?string => $action->name ?? null, array_values($answer->actions))));
    }
}
