<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Transport\PollableTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use GuzzleHttp\Promise\Promise;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Driving {@see Scheduler::pump()} from a host event loop via {@see Scheduler::setWaiter()}.
 */
final class HostWaiterTest extends TestCase
{
    /** @var list<VirtualSidecar> keeps the weakly held tickers alive for the length of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        Scheduler::get()->setWaiter(null);
        self::assertSame(0, Scheduler::get()->liveTasks(), 'no task outlives its group');
    }

    public function testHostWaiterSuspendsCallerWhileExternalPumpDrivesTheGroup(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 3, 'fast' => 1]);
        $wakeups = 0;
        $pumps = 0;
        $scheduler = Scheduler::get();
        $scheduler->setWaiter(static function (\Closure $whenSettled) use (&$wakeups): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            $whenSettled(static function () use ($fiber, &$wakeups): void {
                ++$wakeups;
                $fiber->resume();
            });
            \Fiber::suspend();
        });

        $hostFiber = new \Fiber(static fn(): array => Concurrent::all(
            static fn(): string => $state->get('s', 'slow')->key,
            static fn(): string => $state->get('s', 'fast')->key,
        ));
        $hostFiber->start();

        self::assertTrue($hostFiber->isSuspended(), 'top-level all() yielded to the host instead of blocking');
        self::assertSame(2, $scheduler->liveTasks());
        self::assertSame(2, $scheduler->inFlight());

        while ($hostFiber->isSuspended()) {
            ++$pumps;
            $scheduler->pump();
        }

        self::assertSame(['slow', 'fast'], $hostFiber->getReturn());
        self::assertSame(1, $wakeups, 'settlement listener fires exactly once');
        self::assertSame(3, $pumps);
        self::assertSame(3, $sidecar->now);
    }

    public function testTwoHostFibersShareOnePumpLoopConcurrently(): void
    {
        [$state, $sidecar] = $this->sidecar(['a' => 2, 'b' => 3, 'c' => 1, 'd' => 3]);
        $scheduler = Scheduler::get();
        $scheduler->setWaiter(static function (\Closure $whenSettled): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            $whenSettled(static fn() => $fiber->resume());
            \Fiber::suspend();
        });

        $first = new \Fiber(static fn(): array => Concurrent::all(
            static fn(): string => $state->get('s', 'a')->key,
            static fn(): string => $state->get('s', 'b')->key,
        ));
        $second = new \Fiber(static fn(): array => Concurrent::all(
            static fn(): string => $state->get('s', 'c')->key,
            static fn(): string => $state->get('s', 'd')->key,
        ));
        $first->start();
        $second->start();

        self::assertSame(4, $scheduler->liveTasks());

        while ($first->isSuspended() || $second->isSuspended()) {
            $scheduler->pump();
        }

        self::assertSame(['a', 'b'], $first->getReturn());
        self::assertSame(['c', 'd'], $second->getReturn());
        self::assertSame(3, $sidecar->now, 'both host groups progressed together in three ticks');
    }

    public function testNestedGroupInsideTaskDoesNotInvokeTheHostWaiter(): void
    {
        [$state] = $this->sidecar(['a' => 2, 'b' => 2]);
        $waiterCalls = 0;
        $scheduler = Scheduler::get();
        $scheduler->setWaiter(static function (\Closure $whenSettled) use (&$waiterCalls): void {
            ++$waiterCalls;
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            $whenSettled(static fn() => $fiber->resume());
            \Fiber::suspend();
        });

        $host = new \Fiber(static fn(): array => Concurrent::all(
            static fn(): array => Concurrent::all(static fn(): string => $state->get('s', 'a')->key),
            static fn(): string => $state->get('s', 'b')->key,
        ));
        $host->start();
        while ($host->isSuspended()) {
            $scheduler->pump();
        }

        self::assertSame([['a'], 'b'], $host->getReturn());
        self::assertSame(1, $waiterCalls, 'only the top-level group invokes the host waiter');
    }

    public function testWaiterWakesOnlyAfterCancellationAndDescendantCleanupFinish(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'deep' => 9, 'cleanup' => 2], failing: ['bad']);
        $log = [];
        $scheduler = Scheduler::get();
        $scheduler->setWaiter(static function (\Closure $whenSettled) use (&$log): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            $whenSettled(static function () use ($fiber, &$log): void {
                $log[] = 'host woken';
                $fiber->resume();
            });
            \Fiber::suspend();
        });

        $host = new \Fiber(static function () use ($state, &$log): string {
            try {
                Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use (
                    $state,
                    &$log,
                ): mixed {
                    try {
                        return $state->get('s', 'deep');
                    } catch (TaskCancelled $e) {
                        $state->get('s', 'cleanup');
                        $log[] = 'cleanup done';

                        throw $e;
                    }
                });
            } catch (DaprException $e) {
                return $e->getMessage();
            }

            return 'no error';
        });

        $host->start();
        while ($host->isSuspended()) {
            $scheduler->pump();
        }

        self::assertStringContainsString('bad', $host->getReturn());
        self::assertSame(['cleanup done', 'host woken'], $log);
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testSynchronousSettlementListenerObservesZeroInFlightAfterCancellation(): void
    {
        // Use a transport/ticker whose in-flight count decrements via Guzzle's promise queue (like CurlTicker),
        // not synchronously inside cancel(), so waking before Utils::queue()->run() leaves inFlight > 0.
        $transport = new class implements PollableTransport, Ticker {
            public int $inFlight = 0;
            /** @var list<array{int, Promise<Response, mixed>, bool}> */
            private array $pending = [];
            private int $now = 0;

            #[\Override]
            public function isPolled(): bool
            {
                return true;
            }

            #[\Override]
            public function request(string $method, string $path, array $options = []): PromiseInterface
            {
                $fail = str_ends_with($path, '/bad');
                $due = $this->now + ($fail ? 1 : 9);
                $promise = new Promise(null, static function () use (&$promise): void {
                    $promise->reject(new \RuntimeException('cancelled'));
                });
                ++$this->inFlight;
                $settled = function (): void {
                    --$this->inFlight;
                };
                $promise->then($settled, $settled);
                $this->pending[] = [$due, $promise, $fail];

                return $promise;
            }

            #[\Override]
            public function tick(): void
            {
                ++$this->now;
                foreach ($this->pending as $i => [$due, $promise, $fail]) {
                    if ($due > $this->now) {
                        continue;
                    }
                    unset($this->pending[$i]);
                    if ($promise->getState() !== PromiseInterface::PENDING) {
                        continue;
                    }
                    if ($fail) {
                        $promise->reject(new DaprException('bad failed', statusCode: 500));
                    } else {
                        $promise->resolve(new Response(200, [], 'null'));
                    }
                }
            }

            #[\Override]
            public function inFlight(): int
            {
                return $this->inFlight;
            }
        };
        $scheduler = Scheduler::get();
        $scheduler->attach($transport);
        $state = new StateHandler($transport);

        $observedInFlight = null;
        $observedLiveTasks = null;
        $pendingResume = null;
        $scheduler->setWaiter(static function (\Closure $whenSettled) use (
            $scheduler,
            &$observedInFlight,
            &$observedLiveTasks,
            &$pendingResume,
        ): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            $whenSettled(static function () use (
                $fiber,
                $scheduler,
                &$observedInFlight,
                &$observedLiveTasks,
                &$pendingResume,
            ): void {
                $observedInFlight = $scheduler->inFlight();
                $observedLiveTasks = $scheduler->liveTasks();
                $pendingResume = static fn() => $fiber->resume();
            });
            \Fiber::suspend();
        });

        $host = new \Fiber(static function () use ($state): string {
            try {
                Concurrent::all(
                    static fn(): mixed => $state->get('s', 'bad'),
                    static fn(): mixed => $state->get('s', 'slow1'),
                    static fn(): mixed => $state->get('s', 'slow2'),
                );
            } catch (DaprException $e) {
                return $e->getMessage();
            }

            return 'no error';
        });

        $host->start();
        while ($host->isSuspended()) {
            $scheduler->pump();
            if ($pendingResume !== null) {
                $resume = $pendingResume;
                $pendingResume = null;
                $resume();
            }
        }

        self::assertStringContainsString('bad', $host->getReturn());
        self::assertSame(0, $observedInFlight, 'cancelled calls have already drained before the waiter wakes');
        self::assertSame(0, $observedLiveTasks);
    }

    public function testUnrelatedPromiseCallbackDoesNotRunInsideAnSdkTask(): void
    {
        $taskFiber = null;
        $callbackFiber = null;

        Concurrent::all(static function () use (&$taskFiber, &$callbackFiber): void {
            $taskFiber = \Fiber::getCurrent();
            Utils::queue()->add(static function () use (&$callbackFiber): void {
                $callbackFiber = \Fiber::getCurrent();
            });
            Concurrent::all(static fn(): int => 1);
        });

        self::assertInstanceOf(\Fiber::class, $taskFiber);
        self::assertNotSame(
            $taskFiber,
            $callbackFiber,
            'an unrelated promise callback must not be drained inside the parent SDK task',
        );
    }

    public function testTenThousandImmediateTasksCompleteInLinearTime(): void
    {
        $tasks = array_fill(0, 10_000, static fn(): int => 1);

        $started = hrtime(true);
        $results = Concurrent::all(...$tasks);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertCount(10_000, $results);
        self::assertLessThan(2.0, $seconds, sprintf('10,000 immediate tasks took %.3f s (quadratic scan?)', $seconds));
    }

    public function testThrowingWakeCallbackDoesNotStrandOrCancelAnotherGroup(): void
    {
        [$state] = $this->sidecar(['a' => 1, 'b' => 1, 'c' => 2]);
        $scheduler = Scheduler::get();
        $resumes = [];
        $secondListenerRan = false;
        $nextThrows = true;
        $scheduler->setWaiter(static function (\Closure $whenSettled) use (
            &$resumes,
            &$secondListenerRan,
            &$nextThrows,
        ): void {
            $fiber = \Fiber::getCurrent();
            if ($fiber === null) {
                return;
            }
            if ($nextThrows) {
                $nextThrows = false;
                $whenSettled(static function (): never {
                    throw new \RuntimeException('broken wake callback');
                });
                $whenSettled(static function () use (&$secondListenerRan): void {
                    $secondListenerRan = true;
                });
            } else {
                $whenSettled(static function () use ($fiber, &$resumes): void {
                    $resumes[] = static fn() => $fiber->resume();
                });
            }
            \Fiber::suspend();
        });

        $groupA = new \Fiber(static fn(): array => Concurrent::all(static fn(): string => $state->get('s', 'a')->key));
        $groupB = new \Fiber(static fn(): array => Concurrent::all(static fn(): string => $state->get('s', 'b')->key));
        $groupA->start();
        $groupB->start();

        // An unrelated group C without a waiter drives pump() through both ticks:
        // Group A's throwing wake must neither skip Group A's second listener, strand Group B, nor cancel Group C.
        $scheduler->setWaiter(null);
        $groupCResult = Concurrent::all(static fn(): string => $state->get('s', 'c')->key);

        foreach ($resumes as $resume) {
            $resume();
        }
        if ($groupA->isSuspended()) {
            $groupA->resume();
        }

        self::assertTrue($secondListenerRan, 'a throwing listener must not skip later listeners on the same group');
        self::assertSame(['c'], $groupCResult);
        self::assertSame(['b'], $groupB->getReturn(), 'Group B woke despite Group A wake throwing');
        self::assertSame(['a'], $groupA->getReturn());
    }

    public function testThrowingWaiterDrivesAsyncFinallyCleanupToSettlementBeforeRethrowing(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 9]);
        $wakeCalled = false;
        $cleanupFinished = false;
        Scheduler::get()->setWaiter(static function (\Closure $whenSettled) use (&$wakeCalled): void {
            $whenSettled(static function () use (&$wakeCalled): void {
                $wakeCalled = true;
            });
            throw new \RuntimeException('host cancelled');
        });

        try {
            Concurrent::all(static function () use ($state, &$cleanupFinished): mixed {
                try {
                    return $state->get('s', 'slow');
                } finally {
                    Concurrent::delay(0.02);
                    $cleanupFinished = true;
                }
            });
            self::fail('the waiter exception must propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('host cancelled', $e->getMessage());
        }

        self::assertTrue($cleanupFinished, 'finally delay finished before the waiter exception reached the caller');
        self::assertFalse($wakeCalled, 'listener was cleared before cancellation unwound the group');
        self::assertSame(0, Scheduler::get()->liveTasks());
        self::assertSame(0, Scheduler::get()->inFlight());
        self::assertSame(1, $sidecar->cancelled);
    }

    public function testWaiterReturningEarlyFallsBackToDefaultPumpLoop(): void
    {
        [$state] = $this->sidecar(['a' => 2, 'b' => 1]);
        $waiterCalled = false;
        Scheduler::get()->setWaiter(static function (\Closure $whenSettled) use (&$waiterCalled): void {
            $waiterCalled = true;

            // caller outside the host loop: return without suspending
        });

        $keys = Concurrent::all(
            static fn(): string => $state->get('s', 'a')->key,
            static fn(): string => $state->get('s', 'b')->key,
        );

        self::assertTrue($waiterCalled);
        self::assertSame(['a', 'b'], $keys);
    }

    public function testThrowingWaiterCancelsGroupWithoutInvokingStaleSettlementListener(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 9]);
        $wakeCalled = false;
        $finallyRan = false;
        Scheduler::get()->setWaiter(static function (\Closure $whenSettled) use (&$wakeCalled): void {
            $whenSettled(static function () use (&$wakeCalled): void {
                $wakeCalled = true;
            });
            throw new \RuntimeException('host cancelled');
        });

        try {
            Concurrent::all(static function () use ($state, &$finallyRan): mixed {
                try {
                    return $state->get('s', 'slow');
                } finally {
                    $finallyRan = true;
                }
            });
            self::fail('the waiter exception must propagate');
        } catch (\RuntimeException $e) {
            self::assertSame('host cancelled', $e->getMessage());
        }

        self::assertTrue($finallyRan, 'pending tasks were cancelled and unwound');
        self::assertFalse($wakeCalled, 'listener was cleared before cancellation unwound the group');
        self::assertSame(1, $sidecar->cancelled);
        self::assertSame(0, $sidecar->inFlight());
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     *
     * @return array{StateHandler, VirtualSidecar}
     */
    private function sidecar(array $latency = [], array $failing = []): array
    {
        $sidecar = new VirtualSidecar($latency, $failing);
        Scheduler::get()->attach($sidecar);
        $this->sidecars[] = $sidecar;

        return [new StateHandler($sidecar), $sidecar];
    }
}
