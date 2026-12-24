<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow;

use Closure;
use Dapr\Bridge\Amp\HostLoop;
use Dapr\Concurrency\Concurrent;
use Dapr\Testing\WorkflowTester;
use Dapr\Workflow\Registry;
use Dapr\Workflow\Task;
use Dapr\Workflow\WorkflowContext;
use Fiber;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Throwable;

/**
 * A workflow can wait only with await(), and only on its own fiber.
 */
final class WrongWaitTest extends TestCase
{
    private const string OTHER_FIBER = 'await() works only in the workflow function';

    private const string OTHER_WAIT = 'Something other than await() has suspended the workflow';

    /**
     * @return array<string, array{Closure(Task<mixed>): mixed, string}>
     */
    public static function wrongWaits(): array
    {
        return [
            'new Fiber' => [static fn(Task $task) => new Fiber(static fn(): mixed => $task->await())->start(), self::OTHER_FIBER],
            'Concurrent::all()' => [static fn(Task $task) => Concurrent::all(
                static fn(): mixed => Concurrent::delay(0.001),
                static fn(): mixed => $task->await(),
            ), self::OTHER_FIBER],
            'Amp\delay()' => [static fn() => \Amp\delay(0.001), self::OTHER_WAIT],
            'Fiber::suspend()' => [static fn() => Fiber::suspend('x'), self::OTHER_WAIT],
        ];
    }

    /**
     * @param Closure(Task<mixed>): mixed $wait
     */
    #[DataProvider('wrongWaits')]
    public function testTheWorkflowFailsEvenIfItCatchesTheError(Closure $wait, string $message): void
    {
        $workflows = [
            'goes on to its end' => static function (WorkflowContext $ctx) use ($wait): string {
                try {
                    $wait($ctx->callActivity('Work'));
                } catch (Throwable) {
                }

                return 'wrong result';
            },
            'waits again' => static function (WorkflowContext $ctx) use ($wait): mixed {
                try {
                    $wait($ctx->callActivity('Work'));
                } catch (Throwable) {
                }

                return $ctx->waitForExternalEvent('never')->await();
            },
            'throws another error' => static function (WorkflowContext $ctx) use ($wait): void {
                try {
                    $wait($ctx->callActivity('Work'));
                } catch (Throwable) {
                    throw new \DomainException('something else');
                }
            },
            'continues as new' => static function (WorkflowContext $ctx) use ($wait): void {
                try {
                    $wait($ctx->callActivity('Work'));
                } catch (Throwable) {
                    $ctx->continueAsNew(null);
                }
            },
        ];
        foreach ($workflows as $title => $workflow) {
            $instance = new WorkflowTester(self::registry($workflow))->start('W');
            self::assertStringContainsString($message, (string) $instance->failure()?->errorMessage, $title);
        }
        EventLoop::run(); // what the library has planned must not wake up the workflow
    }

    public function testAWorkflowThatWaitsForATaskOfAnotherOneFailsEvenIfItCatchesTheError(): void
    {
        $kept = null;
        $registry = self::registry(static function (WorkflowContext $ctx) use (&$kept): mixed {
            $kept ??= $ctx->callActivity('Work');
            try {
                return $kept->await();
            } catch (LogicException) {
                return 'wrong result';
            }
        });
        $tester = new WorkflowTester($registry);
        $tester->start('W', instanceId: 'a');

        self::assertStringContainsString(self::OTHER_FIBER, (string) $tester->start('W', instanceId: 'b')->failure()?->errorMessage);
    }

    public function testAwaitAfterTheWorkflow(): void
    {
        $task = null;
        new WorkflowTester(self::registry(static function (WorkflowContext $ctx) use (&$task): void {
            $task = $ctx->callActivity('Work');
        }))->start('W');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(self::OTHER_FIBER);
        $task->await();
    }

    /**
     * The worker itself runs its turns in tasks, and a host loop may drive these.
     */
    public function testWorkflowsRunInTasksAndUnderAHostLoop(): void
    {
        $turns = static function (): array {
            $run = static function (): mixed {
                Concurrent::delay(0.001);

                return new WorkflowTester(self::registry(static fn(WorkflowContext $ctx): array => [
                    ...Concurrent::all(static fn(): int => 1, static fn(): int => 2),
                    $ctx->callActivity('Work')->await(),
                ]))->start('W')->output();
            };

            return Concurrent::all($run, $run);
        };
        self::assertSame([[1, 2, 'done'], [1, 2, 'done']], $turns());

        $loop = new HostLoop();
        $loop->install();
        try {
            self::assertSame([[1, 2, 'done'], [1, 2, 'done']], \Amp\async($turns)->await());
        } finally {
            $loop->stop();
        }
    }

    private static function registry(Closure $workflow): Registry
    {
        return new Registry()->workflow('W', $workflow)->activity('Work', static fn(): string => 'done');
    }
}
