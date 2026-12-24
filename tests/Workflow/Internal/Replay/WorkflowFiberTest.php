<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Amp\DeferredFuture;
use Dapr\Bridge\Amp\HostLoop;
use Dapr\Concurrency\Concurrent;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\History\Completed;
use Dapr\Workflow\Internal\History\Failed;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\TaskScheduled;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Task;
use Dapr\Workflow\TaskFailedException;
use Dapr\Workflow\WorkflowContext;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * EXPERIMENT: checks 2 and 3, a workflow that waits with await() on its own fiber.
 */
final class WorkflowFiberTest extends TestCase
{
    /** @param list<HistoryEvent> $past */
    private static function turn(\Closure $workflow, array $past = []): OrchestrationResult
    {
        return new OrchestrationExecutor('instance')->execute($workflow, null, $past);
    }

    /** @return list<HistoryEvent> */
    private static function done(int $id, string $name, mixed $result): array
    {
        return [new HistoryEvent(new TaskScheduled($id, $name)), new HistoryEvent(new Completed($id, $result))];
    }

    /** @return list<string> */
    private static function names(OrchestrationResult $result): array
    {
        return array_values(array_map(static fn(object $action): string => $action->name ?? $action::class, $result->actions));
    }

    public function testFinallyRunsAtTheEndOfTheTurnWithoutBeingRecorded(): void
    {
        $log = [];
        $workflow = static function (WorkflowContext $context) use (&$log): string {
            $context->setCustomStatus('working');
            try {
                $first = $context->callActivity('First')->await();
                $log[] = $first;

                return $context->callActivity('Second')->await();
            } finally {
                $log[] = 'finally';
                $context->setCustomStatus('cleaned');
                $context->scheduleNewWorkflow('Audit');
                $context->isPatched('new-cleanup');
                $context->callActivity('Unlock')->await();
                $log[] = $context->isReplaying() ? 'unlocked, silent' : 'unlocked';
            }
        };

        gc_disable(); // nothing may depend on a garbage collection
        try {
            $waiting = self::turn($workflow);
            self::assertSame(['finally', 'unlocked, silent'], $log);
            self::assertSame(['First'], self::names($waiting));
            self::assertSame('working', $waiting->customStatus);

            $log = [];
            $later = self::turn($workflow, self::done(1, 'First', 'one'));
            self::assertSame(['one', 'finally', 'unlocked, silent'], $log);
            self::assertSame(['Second'], self::names($later));
        } finally {
            gc_enable();
        }

        $log = [];
        $past = [...self::done(1, 'First', 'one'), ...self::done(2, 'Second', 'two')];
        self::assertSame(['Audit', 'Unlock'], self::names(self::turn($workflow, $past)), 'the real finally is recorded');
        self::assertSame(['one', 'finally'], array_slice($log, 0, 2));
    }

    public function testFinallyRunsAtTheEndOfTheTurnAlsoWhenTheWorkflowHoldsItsOwnFiber(): void
    {
        $log = [];
        $result = self::turn(static function (WorkflowContext $context) use (&$log): void {
            $me = \Fiber::getCurrent();
            try {
                $context->callActivity('Work')->await();
            } finally {
                $context->callActivity('Cleanup');
                $log[] = $me instanceof \Fiber;
            }
        });

        self::assertSame([true], $log);
        self::assertSame(['Work'], self::names($result));
    }

    public function testAFailureIsThrownWhereTheWorkflowWaitsInAHelper(): void
    {
        $helper = static fn(WorkflowContext $context): mixed => $context->callActivity('Charge')->await();
        $workflow = static function (WorkflowContext $context) use ($helper): string {
            try {
                return array_map(static fn(): mixed => $helper($context), [1])[0];
            } catch (TaskFailedException $failure) {
                return 'caught ' . $failure->getMessage();
            }
        };
        $result = self::turn($workflow, [
            new HistoryEvent(new TaskScheduled(1, 'Charge')),
            new HistoryEvent(new Failed(1, new FailureDetails('Declined', 'no money'))),
        ]);

        $completion = array_values($result->actions)[0];
        self::assertInstanceOf(CompleteOrchestration::class, $completion);
        self::assertStringContainsString("no money", json_encode($completion->result));
    }

    /** @return array<string, array{\Closure(Task<mixed>): mixed}> */
    public static function foreignFibers(): array
    {
        return [
            'new Fiber' => [static fn(Task $task) => new \Fiber(static fn(): mixed => $task->await())->start()],
            'Concurrent::all()' => [static fn(Task $task) => Concurrent::all(
                static fn(): mixed => Concurrent::delay(0.001),
                static fn(): mixed => $task->await(),
            )],
            'Concurrent::race()' => [static fn(Task $task) => Concurrent::race(static fn(): mixed => $task->await())],
        ];
    }

    /** @param \Closure(Task<mixed>): mixed $wait */
    #[DataProvider('foreignFibers')]
    public function testAwaitInAnotherFiberExplainsWhatToDo(\Closure $wait): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('await() was called in another fiber');
        self::turn(static fn(WorkflowContext $context): mixed => $wait($context->callActivity('Work')));
    }

    public function testAwaitInAmpExplainsWhatToDo(): void
    {
        $message = null;
        self::turn(static function (WorkflowContext $context) use (&$message): void {
            $task = $context->callActivity('Work');
            \Amp\async(static function () use ($task, &$message): void {
                try {
                    $task->await();
                } catch (LogicException $error) {
                    $message = $error->getMessage();
                }
            })->ignore();
        });
        \Revolt\EventLoop::run();
        self::assertStringContainsString('await() was called in another fiber', (string) $message);
    }

    /** @return array<string, array{\Closure(): mixed}> */
    public static function foreignWaits(): array
    {
        return [
            'Amp\delay()' => [static fn() => \Amp\delay(0.01)],
            'Future::await()' => [static fn() => \Amp\async(static fn(): int => 1)->await()],
            'a future that never completes' => [static fn() => new DeferredFuture()->getFuture()->await()],
            'Fiber::suspend()' => [static fn() => \Fiber::suspend('x')],
        ];
    }

    /** @param \Closure(): mixed $wait */
    #[DataProvider('foreignWaits')]
    public function testAnotherLibraryCannotSuspendTheWorkflow(\Closure $wait): void
    {
        $steps = [];
        try {
            self::turn(static function (WorkflowContext $context) use ($wait, &$steps): void {
                $steps[] = 'before';
                try {
                    $wait();
                    $steps[] = 'after';
                } catch (LogicException) {
                    $steps[] = 'caught';
                }
            });
            self::fail('no error');
        } catch (LogicException $error) {
            self::assertStringContainsString('Something other than await() has suspended the workflow', $error->getMessage());
        }
        \Revolt\EventLoop::run(); // the timer of the library fires, and must not wake the workflow
        self::assertSame(['before', 'caught'], $steps, 'the workflow fails although it catches the error');
    }

    public function testConcurrentAllInsideTheWorkflowFunctionStillWorks(): void
    {
        $result = self::turn(static function (WorkflowContext $context): array {
            $ready = Concurrent::all(
                static function (): int { Concurrent::delay(0.001); return 1; },
                static fn(): int => 2,
            );

            return [...$ready, $context->callActivity('Work')->await()];
        }, self::done(1, 'Work', 3));

        self::assertSame([1, 2, 3], array_values($result->actions)[0]->result);
    }

    /** The worker itself runs its turns in the tasks of a group. */
    public function testTurnsRunInTasksAndInAmp(): void
    {
        $workflow = static fn(WorkflowContext $context): mixed => $context->callActivity('Work')->await();
        $past = self::done(1, 'Work', 'ok');
        $turn = static function () use ($workflow, $past): array {
            Concurrent::delay(0.001);
            $waiting = self::names(self::turn($workflow));

            return [$waiting, array_values(self::turn($workflow, $past)->actions)[0]->result];
        };

        self::assertSame([[['Work'], 'ok'], [['Work'], 'ok']], Concurrent::all($turn, $turn));

        $loop = new HostLoop();
        $loop->install();
        try {
            self::assertSame(
                [[['Work'], 'ok'], [['Work'], 'ok']],
                \Amp\async(static fn(): array => Concurrent::all($turn, $turn))->await(),
            );
        } finally {
            $loop->stop();
        }
    }

    public function testAwaitOutsideAnyWorkflow(): void
    {
        $task = null;
        self::turn(static function (WorkflowContext $context) use (&$task): void {
            $task = $context->callActivity('Work');
        });
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('await() was called outside the fiber of a workflow');
        $task->await();
    }

    public function testAwaitInAWorkflowThatYields(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('write "yield $task"');
        self::turn(static function (WorkflowContext $context): \Generator {
            yield $context->createTimer(1);
            $context->callActivity('Work')->await();
        }, [
            new HistoryEvent(new \Dapr\Workflow\Internal\History\TimerCreated(1, 'createTimer')),
            new HistoryEvent(new Completed(1, null)),
        ]);
    }
}
