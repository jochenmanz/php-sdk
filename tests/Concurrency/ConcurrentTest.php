<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Closure;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\State\StateItem;
use Dapr\Tests\Mocks\VirtualSidecar;
use Fiber;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConcurrentTest extends TestCase
{
    /** @var list<VirtualSidecar> retains weakly held tickers for the duration of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks(), 'No task should outlive its group');
        self::assertSame(0, Scheduler::get()->inFlight(), 'No call or delay should outlive its group');
    }

    public function testAllWaitsForEverythingAtOnceAndKeepsNamesAndOrder(): void
    {
        [$get, $sidecar] = $this->sidecar(['slow' => 5, 'a' => 3, 'b' => 4, 'fast' => 1]);

        $results = Concurrent::all(
            slow: $get('slow'),
            nested: static fn(): array => Concurrent::all($get('a'), static fn(): array => Concurrent::all($get('b'))),
            fast: $get('fast'),
        );

        self::assertSame(['slow' => 'slow', 'nested' => ['a', ['b']], 'fast' => 'fast'], $results);
        self::assertSame(5, $sidecar->now, 'Together, the calls should take as long as the slowest one');
    }

    public function testNothingToDo(): void
    {
        self::assertSame([], Concurrent::all());

        $this->expectException(\InvalidArgumentException::class);
        Concurrent::race();
    }

    public function testAFailureCancelsTheOthersAndIsThrownAfterTheirCleanup(): void
    {
        [$get, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 90, 'deep' => 90, 'cleanup' => 3], failing: ['bad']);
        $log = [];

        try {
            Concurrent::all(
                static fn(): array => Concurrent::all($get('bad')),
                static function () use ($get, &$log): void {
                    try {
                        $get('slow')();
                    } catch (DaprException) {
                        $log[] = 'a cancellation is no DaprException';
                    }
                    $log[] = 'went on';
                },
                static function () use ($get, &$log): void {
                    try {
                        Concurrent::all(static function () use ($get, &$log): void {
                            try {
                                $get('deep')();
                            } catch (TaskCancelled) {
                                $log[] = $get('cleanup')();
                            }
                        });
                    } finally {
                        $log[] = 'parent';
                    }
                },
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(['cleanup', 'parent'], $log);
        self::assertSame(2, $sidecar->cancelled);
        self::assertSame(4, $sidecar->now, 'The group should wait for the cleanup, not for the slow calls');
    }

    public function testOfSeveralFailuresTheFirstIsThrown(): void
    {
        $keys = ['k0', 'k1', 'k2'];
        [$get] = $this->sidecar(failing: $keys);

        $this->expectException(DaprException::class);
        $this->expectExceptionMessage('k0');
        Concurrent::all(...array_map($get, $keys));
    }

    public function testAFailureBeforeAnyCallCancelsTheOthers(): void
    {
        [$get, $sidecar] = $this->sidecar(['slow' => 9]);

        $hasBegun = false;

        try {
            Concurrent::all(
                $get('slow'),
                static fn(): never => throw new \DomainException('immediately'),
                static function () use (&$hasBegun): void {
                    $hasBegun = true;
                },
            );
            self::fail('Expected failure to be rethrown');
        } catch (\DomainException) {
        }

        self::assertSame([1, 0], [$sidecar->cancelled, $sidecar->now]);
        self::assertFalse($hasBegun);
    }

    public function testACallTheSchedulerCannotPollIsNotHeldUpByOtherClientsTraffic(): void
    {
        [$get, $busy] = $this->sidecar(['slow' => 9]);
        $foreign = new StateHandler(new VirtualSidecar(['f' => 2], polled: false));

        $results = Concurrent::all($get('slow'), static fn(): array => [$foreign->get('s', 'f')->key, $busy->now]);

        self::assertSame(['slow', ['f', 0]], $results);
    }

    public function testACallThatACancelledTaskStartsIsAbortedInsteadOfSentLater(): void
    {
        $sidecar = new VirtualSidecar(defaultLatency: 5);
        Scheduler::get()->attach($sidecar);
        $caught = null;

        $this->cancelWhileRunning(static function () use ($sidecar, &$caught): void {
            try {
                new StateHandler($sidecar)->save('store', new StateItem('key', 'value'));
            } catch (TaskCancelled $cancelled) {
                $caught = $cancelled;
                throw $cancelled;
            }
        });

        self::assertInstanceOf(TaskCancelled::class, $caught);
        self::assertSame(1, $sidecar->cancelled);
    }

    public function testAGroupThatACancelledTaskStartsEndsBeforeTheTask(): void
    {
        $log = [];

        $this->cancelWhileRunning(static function () use (&$log): void {
            try {
                Concurrent::all(static function () use (&$log): void {
                    try {
                        Concurrent::delay(5.0);
                        $log[] = 'went on';
                    } finally {
                        Concurrent::delay(0.002);
                        $log[] = 'child cleaned up';
                    }
                });
            } catch (TaskCancelled $cancelled) {
                $log[] = 'parent cancelled';
                throw $cancelled;
            }
        });

        self::assertSame(['child cleaned up', 'parent cancelled'], $log);
    }

    /**
     * Runs `$next` in a task whose sibling fails while it runs: a group in a raw fiber drives the scheduler meanwhile.
     */
    private function cancelWhileRunning(Closure $next): void
    {
        try {
            Concurrent::all(static function () use ($next): void {
                new Fiber(static fn() => Concurrent::all(static fn() => Concurrent::delay(0.01)))->start();
                $next();
            }, static function (): never {
                Concurrent::delay(0.001);
                throw new RuntimeException('sibling');
            });
            self::fail('The failure of the sibling should be thrown');
        } catch (RuntimeException $failure) {
            self::assertSame('sibling', $failure->getMessage());
        }
    }

    public function testTheFirstSuccessWinsARaceAndCancelsEverythingElse(): void
    {
        [$get, $sidecar] = $this->sidecar(['slow' => 9, 'fast' => 1, 'bad' => 5, 'deep' => 9], failing: ['bad']);
        $unwound = [];

        $winner = Concurrent::race(
            $get('slow'),
            $get('fast'),
            $get('bad'),
            static function () use (&$unwound): void {
                try {
                    Concurrent::delay(60.0);
                } finally {
                    $unwound[] = 'delay';
                }
            },
            static function () use ($get, &$unwound): void {
                try {
                    Concurrent::all(static function () use ($get, &$unwound): void {
                        try {
                            $get('deep')();
                        } finally {
                            $unwound[] = 'descendant';
                        }
                    });
                } finally {
                    $unwound[] = 'parent';
                }
            },
        );

        self::assertSame('fast', $winner);
        self::assertSame(1, $sidecar->now);
        self::assertSame(3, $sidecar->cancelled);
        self::assertContains('delay', $unwound);
        self::assertSame(['descendant', 'parent'], array_values(array_diff($unwound, ['delay'])));
    }

    public function testARaceInAGroupCancelsOnlyItsOwnLosers(): void
    {
        [$get, $sidecar] = $this->sidecar(['fast' => 2, 'loser' => 9, 'sibling' => 3]);

        $results = Concurrent::all(static fn(): string => Concurrent::race($get('fast'), $get('loser')), $get('sibling'));

        self::assertSame(['fast', 'sibling'], $results);
        self::assertSame([3, 1], [$sidecar->now, $sidecar->cancelled]);
    }

    /** What a loser does when it is cancelled must not count, or a race would return the result of its cleanup. */
    #[TestWith(['good', false])]
    #[TestWith(['good', true])]
    #[TestWith(['bad', false])]
    public function testACancelledTaskDoesNotChangeTheOutcomeOfARace(string $first, bool $loserThrows): void
    {
        [$get, $sidecar] = $this->sidecar(['slow' => 9], failing: ['bad']);

        try {
            $outcome = Concurrent::race($get($first), static function () use ($get, $loserThrows): string {
                try {
                    return $get('slow')();
                } catch (TaskCancelled) {
                    return $loserThrows ? throw new RuntimeException('cleanup failed') : 'cleaned up';
                }
            });
        } catch (DaprException $failure) {
            $outcome = $failure->getDaprErrorCode();
        }

        self::assertSame($first === 'good' ? 'good' : 'ERR_BOOM', $outcome);
        self::assertSame([1, 1], [$sidecar->now, $sidecar->cancelled]);
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     *
     * @return array{Closure(string): (Closure(): string), VirtualSidecar} makes a task that reads a key and returns its name
     */
    private function sidecar(array $latency = [], array $failing = []): array
    {
        $sidecar = new VirtualSidecar($latency, $failing);
        Scheduler::get()->attach($sidecar);
        $this->sidecars[] = $sidecar;
        $state = new StateHandler($sidecar);

        return [static fn(string $key): Closure => static fn(): string => $state->get('s', $key)->value['key'], $sidecar];
    }
}
