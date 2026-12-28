<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Closure;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\HostDriver;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use Fiber;
use GuzzleHttp\Promise\Utils;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** An event loop of the host drives the tasks through {@see HostDriver}, as the adapters in `Dapr\Bridge` do. */
final class HostDriverTest extends TestCase
{
    /** @var list<VirtualSidecar> retains weakly held tickers for the duration of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        HostDriver::setWaiter(null);
        self::assertTrue(HostDriver::isIdle(), 'No task or call should outlive its group');
    }

    public function testTheTimerOfTheHostDrivesSeveralGroupsWhileTheirCallersAreSuspended(): void
    {
        [$state, $sidecar] = $this->sidecar(['a' => 2, 'b' => 3, 'c' => 1, 'd' => 3]);
        $get = static fn(string $key): Closure => static fn(): string => $state->get('s', $key)->key;
        $suspended = 0;
        $woken = 0;
        HostDriver::setWaiter(static function (Closure $whenSettled) use (&$suspended, &$woken): void {
            ++$suspended;
            $fiber = Fiber::getCurrent();
            $whenSettled(static function () use ($fiber, &$woken): void {
                ++$woken;
                $fiber?->resume();
            });
            Fiber::suspend();
        });
        $first = new Fiber(static fn(): array => Concurrent::all($get('a'), static fn(): array => Concurrent::all($get('b'))));
        $second = new Fiber(static fn(): string => Concurrent::race($get('c'), $get('d')));

        $first->start();
        $second->start();
        self::assertFalse(HostDriver::isIdle());
        $this->pumpUntilReturned($first, $second);

        self::assertSame(['a', ['b']], $first->getReturn());
        self::assertSame('c', $second->getReturn());
        self::assertSame(3, $sidecar->now, 'Both groups should wait at the same time');
        self::assertSame([2, 2], [$suspended, $woken], 'The host waits for the outer groups only, and is woken once for each');
    }

    public function testTheTimerIsNeededWhileACallOutsideOfAllTasksIsInFlight(): void
    {
        [, $sidecar] = $this->sidecar(['a' => 2]);
        $answer = $sidecar->request('GET', '/v1.0/state/s/a');

        self::assertFalse(HostDriver::isIdle());
        for ($i = 0; $i < 5; $i++) {
            HostDriver::pump();
        }
        self::assertTrue(HostDriver::isIdle());
        self::assertSame('fulfilled', $answer->getState());
    }

    public function testTheHostIsWokenOnceTheCleanupOfAFailedGroupIsDone(): void
    {
        [$state] = $this->sidecar(['bad' => 1, 'deep' => 9, 'cleanup' => 2], failing: ['bad']);
        $log = [];
        HostDriver::setWaiter(static function (Closure $whenSettled) use (&$log): void {
            $fiber = Fiber::getCurrent();
            $whenSettled(static function () use ($fiber, &$log): void {
                $log[] = HostDriver::isIdle() ? 'woken' : 'woken too early';
                $fiber?->resume();
            });
            Fiber::suspend();
        });
        $host = new Fiber(static function () use ($state, &$log): string {
            try {
                Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use ($state, &$log): void {
                    try {
                        $state->get('s', 'deep');
                    } catch (TaskCancelled) {
                        $state->get('s', 'cleanup');
                        $log[] = 'cleanup done';
                    }
                });
            } catch (DaprException $failure) {
                return $failure->getMessage();
            }

            return 'no error';
        });

        $host->start();
        $this->pumpUntilReturned($host);

        self::assertStringContainsString('bad', $host->getReturn());
        self::assertSame(['cleanup done', 'woken'], $log);
    }

    public function testABrokenWakeCallbackDoesNotHoldUpOtherGroups(): void
    {
        [$state] = $this->sidecar(['a' => 1, 'b' => 1]);
        $broken = true;
        HostDriver::setWaiter(static function (Closure $whenSettled) use (&$broken): void {
            $fiber = Fiber::getCurrent();
            if ($broken) {
                $broken = false;
                $whenSettled(static fn(): never => throw new RuntimeException('broken wake callback'));
            }
            $whenSettled(static fn(): mixed => $fiber?->resume());
            Fiber::suspend();
        });
        $hosts = array_map(static fn(string $key): Fiber => new Fiber(
            static fn(): array => Concurrent::all(static fn(): string => $state->get('s', $key)->key),
        ), ['a', 'b']);

        array_walk($hosts, static fn(Fiber $host) => $host->start());
        $this->pumpUntilReturned(...$hosts);

        self::assertSame([['a'], ['b']], array_map(static fn(Fiber $host): array => $host->getReturn(), $hosts));
    }

    public function testAHostThatStopsWaitingCancelsTheGroupAndIsNotWokenAnyMore(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 9]);
        $log = [];
        HostDriver::setWaiter(static function (Closure $whenSettled) use (&$log): never {
            $whenSettled(static function () use (&$log): void {
                $log[] = 'woken';
            });
            throw new RuntimeException('host cancelled');
        });

        try {
            Concurrent::all(static function () use ($state, &$log): void {
                try {
                    $state->get('s', 'slow');
                } finally {
                    Concurrent::delay(0.002);
                    $log[] = 'cleanup done';
                }
            });
            self::fail('Expected waiter exception to propagate');
        } catch (RuntimeException $failure) {
            self::assertSame('host cancelled', $failure->getMessage());
        }

        self::assertSame(['cleanup done'], $log);
        self::assertSame(1, $sidecar->cancelled);
    }

    public function testACallOutsideTheHostLoopWaitsForItself(): void
    {
        [$state] = $this->sidecar(['a' => 2]);
        $asked = 0;
        HostDriver::setWaiter(static function () use (&$asked): void {
            ++$asked;
        });

        self::assertSame(['a'], Concurrent::all(static fn(): string => $state->get('s', 'a')->key));
        self::assertSame(1, $asked);
    }

    /** It would see the reentrancy token and the cancellation of a task that it has nothing to do with. */
    public function testAPromiseCallbackOfTheAppDoesNotRunInsideATask(): void
    {
        $task = null;
        $callback = null;

        Concurrent::all(static function () use (&$task, &$callback): void {
            $task = Fiber::getCurrent();
            Utils::queue()->add(static function () use (&$callback): void {
                $callback = [Fiber::getCurrent()];
            });
            Concurrent::all(static fn(): int => 1);
            Concurrent::delay(0.001);
        });

        self::assertInstanceOf(Fiber::class, $task);
        self::assertNotNull($callback);
        self::assertNotSame($task, $callback[0]);
    }

    private function pumpUntilReturned(Fiber ...$hosts): void
    {
        for ($pumps = 0; array_any($hosts, static fn(Fiber $host): bool => !$host->isTerminated()); $pumps++) {
            self::assertLessThan(50, $pumps, 'The host was not woken');
            HostDriver::pump();
        }
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     *
     * @return array{StateHandler, VirtualSidecar}
     */
    private function sidecar(array $latency, array $failing = []): array
    {
        $sidecar = new VirtualSidecar($latency, $failing);
        Scheduler::get()->attach($sidecar);
        $this->sidecars[] = $sidecar;

        return [new StateHandler($sidecar), $sidecar];
    }
}
