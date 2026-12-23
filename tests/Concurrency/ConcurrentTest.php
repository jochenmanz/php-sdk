<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Closure;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\State\StateItem;
use Dapr\Tests\Mocks\VirtualSidecar;
use Fiber;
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
    }

    public function testResultsComeBackInArgumentOrderWhateverTheCompletionOrder(): void
    {
        [$state] = $this->sidecar(['slow' => 5, 'medium' => 3, 'fast' => 1]);

        $keys = Concurrent::all(
            static fn(): string => $state->get('s', 'slow')->key,
            static fn(): string => $state->get('s', 'medium')->key,
            static fn(): string => $state->get('s', 'fast')->key,
        );

        self::assertSame(['slow', 'medium', 'fast'], $keys);
    }

    public function testNamedArgumentsKeepTheirNamesAndOrder(): void
    {
        [$state] = $this->sidecar(['a' => 4, 'b' => 1]);

        $results = Concurrent::all(
            first: static fn(): string => $state->get('s', 'a')->key,
            second: static fn(): string => $state->get('s', 'b')->key,
        );

        self::assertSame(['first' => 'a', 'second' => 'b'], $results);
    }

    public function testEmptyGroupReturnsAnEmptyArray(): void
    {
        self::assertSame([], Concurrent::all());
    }

    public function testCallsOfOneGroupWaitTogetherNotOneAfterAnother(): void
    {
        [$state, $sidecar] = $this->sidecar(array_fill_keys(['a', 'b', 'c', 'd', 'e'], 3));

        Concurrent::all(...array_map(static fn(string $key): Closure => static fn(): mixed => $state->get('s', $key), [
            'a',
            'b',
            'c',
            'd',
            'e',
        ]));

        self::assertSame(3, $sidecar->now, 'Five 3-tick calls should finish in 3 ticks, not 15');
    }

    public function testNestedGroupsRunTogetherWithTheirSiblings(): void
    {
        [$state, $sidecar] = $this->sidecar(['a' => 3, 'b' => 3, 'c' => 3, 'd' => 3]);

        $results = Concurrent::all(
            static fn(): array => Concurrent::all(
                static fn(): string => $state->get('s', 'a')->key,
                static fn(): array => Concurrent::all(
                    static fn(): string => $state->get('s', 'b')->key,
                    static fn(): string => $state->get('s', 'c')->key,
                ),
            ),
            static fn(): string => $state->get('s', 'd')->key,
        );

        self::assertSame([['a', ['b', 'c']], 'd'], $results);
        self::assertSame(3, $sidecar->now);
    }

    public function testFirstFailureCancelsSiblingsAndDescendantsAndRunsTheirFinallyBlocks(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 9, 'deep' => 9], failing: ['bad']);
        $unwound = [];

        try {
            Concurrent::all(
                static fn(): mixed => $state->get('s', 'bad'),
                static function () use ($state, &$unwound): mixed {
                    try {
                        return $state->get('s', 'slow');
                    } finally {
                        $unwound[] = 'sibling';
                    }
                },
                static function () use ($state, &$unwound): mixed {
                    try {
                        return Concurrent::all(static function () use ($state, &$unwound): mixed {
                            try {
                                return $state->get('s', 'deep');
                            } finally {
                                $unwound[] = 'descendant';
                            }
                        });
                    } finally {
                        $unwound[] = 'parent of descendant';
                    }
                },
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertEqualsCanonicalizing(['sibling', 'descendant', 'parent of descendant'], $unwound);
        self::assertSame(2, $sidecar->cancelled, 'Both pending calls should be cancelled');
        self::assertSame(0, $sidecar->inFlight());
        self::assertSame(1, $sidecar->now, 'Group should not wait for slow calls');
    }

    public function testTenSimultaneousFailuresRethrowTheFirstAndDiscardTheRest(): void
    {
        $keys = array_map(static fn(int $n): string => "k{$n}", range(0, 9));
        [$state, $sidecar] = $this->sidecar(failing: $keys);

        try {
            Concurrent::all(...array_map(
                static fn(string $key): Closure => static fn(): mixed => $state->get('s', $key),
                $keys,
            ));
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('k0', $failure->getMessage());
        }

        self::assertSame(0, $sidecar->inFlight());
    }

    public function testFailureBeforeTheFirstAwaitStillCancelsTheOthers(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 9]);

        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'slow'), static function (): never {
                throw new \DomainException('immediately');
            });
            self::fail('Expected failure to be rethrown');
        } catch (\DomainException $failure) {
            self::assertSame('immediately', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->cancelled);
        self::assertSame(0, $sidecar->now);
    }

    public function testFailureInANestedGroupFailsTheOuterGroup(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 9], failing: ['bad']);

        try {
            Concurrent::all(
                static fn(): array => Concurrent::all(static fn(): mixed => $state->get('s', 'bad')),
                static fn(): mixed => $state->get('s', 'slow'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->cancelled);
    }

    public function testTaskCancelledIsNotADaprExceptionSoCatchingOneNeverSwallowsTheOther(): void
    {
        self::assertInstanceOf(DaprThrowable::class, new TaskCancelled());
        self::assertNotInstanceOf(DaprException::class, new TaskCancelled());

        [$state] = $this->sidecar(['bad' => 1, 'slow' => 9], failing: ['bad']);
        $reachedAfterCatch = false;

        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use (
                $state,
                &$reachedAfterCatch,
            ): mixed {
                try {
                    return $state->get('s', 'slow');
                } catch (DaprException) {
                    $reachedAfterCatch = true;
                }
                return null;
            });
        } catch (DaprException) {
        }

        self::assertFalse($reachedAfterCatch);
    }

    public function testUserCodeThatCatchesTaskCancelledCanStillFinishItsCleanupCalls(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 9, 'cleanup' => 2], failing: ['bad']);
        $log = [];

        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use (
                $state,
                &$log,
            ): mixed {
                try {
                    return $state->get('s', 'slow');
                } catch (TaskCancelled) {
                    $log[] = 'cancelled';
                    $state->get('s', 'cleanup');
                    $log[] = 'cleaned up';
                }
                return null;
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage(), 'Original failure must take precedence');
        }

        self::assertSame(['cancelled', 'cleaned up'], $log, 'Group must wait for cleanup calls');
        self::assertContains('cleanup', $sidecar->requested);
    }

    public function testDescendantCleanupFinishesBeforeTheOriginalFailureReachesTheCaller(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'deep' => 9, 'cleanup' => 3], failing: ['bad']);
        $log = [];

        try {
            Concurrent::all(static fn(): mixed => $state->get('s', 'bad'), static function () use (
                $state,
                &$log,
            ): mixed {
                try {
                    return Concurrent::all(static function () use ($state, &$log): mixed {
                        try {
                            return $state->get('s', 'deep');
                        } finally {
                            $state->get('s', 'cleanup');
                            $log[] = 'descendant cleaned up';
                        }
                    });
                } finally {
                    $log[] = 'parent unwound';
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
            $log[] = 'failure reached the caller';
        }

        self::assertSame(['descendant cleaned up', 'parent unwound', 'failure reached the caller'], $log);
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testBlockingCallOutsideAGroupWaitsForTheAnswer(): void
    {
        [$state, $sidecar] = $this->sidecar(['k' => 4]);

        self::assertSame('k', $state->get('s', 'k')->key);
        self::assertSame(4, $sidecar->now);
    }

    public function testPromisesNoTickerDrivesAreWaitedOnBlockingly(): void
    {
        // a user-supplied Guzzle client: its promises settle only when waited on
        $state = new StateHandler(new VirtualSidecar(['a' => 2, 'b' => 3], polled: false));

        $keys = Concurrent::all(
            static fn(): string => $state->get('s', 'a')->key,
            static fn(): string => $state->get('s', 'b')->key,
        );

        self::assertSame(['a', 'b'], $keys);
    }

    public function testGroupWithATickerStillServesPromisesFromOtherClients(): void
    {
        [$ticked] = $this->sidecar(['t' => 2]);
        $foreign = new StateHandler(new VirtualSidecar(['f' => 2], polled: false));

        $keys = Concurrent::all(
            static fn(): string => $ticked->get('s', 't')->key,
            static fn(): string => $foreign->get('s', 'f')->key,
        );

        self::assertSame(['t', 'f'], $keys);
    }

    public function testACallTheSchedulerCannotPollIsNotHeldUpByOtherClientsTraffic(): void
    {
        [$polled, $busy] = $this->sidecar(['slow' => 9]);
        $foreign = new StateHandler(new VirtualSidecar(['f' => 2], polled: false));
        $busyTimeWhenForeignAnswered = null;

        Concurrent::all(static fn(): mixed => $polled->get('s', 'slow'), static function () use (
            $foreign,
            $busy,
            &$busyTimeWhenForeignAnswered,
        ): mixed {
            $foreign->get('s', 'f');
            $busyTimeWhenForeignAnswered = $busy->now;

            return null;
        });

        self::assertSame(
            0,
            $busyTimeWhenForeignAnswered,
            'Unpolled call should not wait for polled client traffic',
        );
    }

    public function testChildrenInheritTheReentrancyTokenOfTheCaller(): void
    {
        $tokens = new ReentrancyTokenContext();
        $tokens->setToken(['main']);

        $seen = Concurrent::all(
            static fn(): array => $tokens->getToken(),
            static function () use ($tokens): array {
                $tokens->setToken(['own']);
                return $tokens->getToken();
            },
            static fn(): array => Concurrent::all(static fn(): array => $tokens->getToken()),
        );

        self::assertSame([['main'], ['own'], [['main']]], $seen);
        self::assertSame(['main'], $tokens->getToken(), 'Child task must not mutate its parent token');
    }

    public function testChildOfATokenHoldingFiberInheritsThatFibersToken(): void
    {
        $tokens = new ReentrancyTokenContext();
        $fiber = new Fiber(static function () use ($tokens): array {
            $tokens->setToken(['fiber']);
            return Concurrent::all(static fn(): array => $tokens->getToken());
        });
        $fiber->start();

        self::assertSame([['fiber']], $fiber->getReturn());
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
        self::assertSame(0, $sidecar->inFlight(), 'Nobody waits for this call any more');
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
        self::assertSame(0, Scheduler::get()->liveTasks());
        self::assertSame(0, Scheduler::get()->inFlight());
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

    public function testRaceReturnsTheFirstSuccessEvenWhenItIsNotTheFirstArgument(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 5, 'fast' => 1]);

        $winner = Concurrent::race(
            static fn(): string => $state->get('s', 'slow')->key,
            static fn(): string => $state->get('s', 'fast')->key,
        );

        self::assertSame('fast', $winner);
        self::assertSame(1, $sidecar->now, 'race() should return on the first response, not the slowest');
        self::assertSame(1, $sidecar->cancelled, 'Pending loser should be cancelled');
        self::assertSame(0, $sidecar->inFlight());
        self::assertSame(0, Scheduler::get()->inFlight());
    }

    public function testRaceCancelsALosingDelayAndRunsItsFinallyBlock(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 2]);
        $unwound = false;

        $started = hrtime(true);
        $winner = Concurrent::race(static fn(): string => $state->get('s', 'fast')->key, static function () use (
            &$unwound,
        ): string {
            try {
                Concurrent::delay(60);
                return 'late';
            } finally {
                $unwound = true;
            }
        });

        self::assertSame('fast', $winner);
        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9, '60 s delay should be cancelled immediately');
        self::assertTrue($unwound, 'Losing delay should cancel and run its finally block');
        self::assertSame(0, Scheduler::get()->inFlight(), 'Losing delay should be removed from the scheduler');
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testASuccessEndsTheRaceBeforeASlowerFailure(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 1, 'bad' => 9], failing: ['bad']);

        self::assertSame('fast', Concurrent::race(
            static fn(): string => $state->get('s', 'fast')->key,
            static fn(): mixed => $state->get('s', 'bad'),
        ));

        self::assertSame(1, $sidecar->now);
        self::assertSame(1, $sidecar->cancelled, 'Failing sibling should be cancelled before it fails');
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testAFailureBeforeAnySuccessCancelsTheLosersAndIsRethrown(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 9], failing: ['bad']);

        try {
            Concurrent::race(
                static fn(): mixed => $state->get('s', 'bad'),
                static fn(): mixed => $state->get('s', 'slow'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->now, 'Failure should end the race immediately');
        self::assertSame(1, $sidecar->cancelled, 'Sibling should be cancelled');
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testALoserThatThrowsWhenCancelledDoesNotChangeTheWinner(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 1, 'slow' => 9]);

        $winner = Concurrent::race(static fn(): string => $state->get('s', 'fast')->key, static function () use (
            $state,
        ): string {
            try {
                return $state->get('s', 'slow')->key;
            } catch (TaskCancelled) {
                throw new RuntimeException('cleanup failed');
            }
        });

        self::assertSame('fast', $winner);
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testALoserThatReturnsWhenCancelledDoesNotChangeTheWinner(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 1, 'slow' => 9]);

        $winner = Concurrent::race(static fn(): string => $state->get('s', 'fast')->key, static function () use (
            $state,
        ): string {
            try {
                return $state->get('s', 'slow')->key;
            } catch (TaskCancelled) {
                return 'x';
            }
        });

        self::assertSame('fast', $winner);
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testASiblingThatReturnsWhenCancelledDoesNotTurnAFailureIntoAWin(): void
    {
        [$state, $sidecar] = $this->sidecar(['bad' => 1, 'slow' => 9], failing: ['bad']);

        try {
            Concurrent::race(static fn(): mixed => $state->get('s', 'bad'), static function () use ($state): string {
                try {
                    return $state->get('s', 'slow')->key;
                } catch (TaskCancelled) {
                    return 'x';
                }
            });
            self::fail('First failure must be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(0, $sidecar->inFlight());
    }

    public function testEmptyRaceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('at least one');

        Concurrent::race();
    }

    public function testRaceNestsInsideAGroupAndCancelsOnlyItsOwnLosers(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 2, 'race-slow' => 9, 'sibling' => 3]);

        $results = Concurrent::all(
            static fn(): string => Concurrent::race(
                static fn(): string => $state->get('s', 'fast')->key,
                static fn(): string => $state->get('s', 'race-slow')->key,
            ),
            static fn(): string => $state->get('s', 'sibling')->key,
        );

        self::assertSame(['fast', 'sibling'], $results);
        self::assertSame(3, $sidecar->now, 'Outer group must still wait for its sibling');
        self::assertSame(1, $sidecar->cancelled, 'Only the race loser should be cancelled');
        self::assertSame(0, $sidecar->inFlight());
    }

    public function testRaceWinsAgainstANestedGroupByCancellingItsDescendants(): void
    {
        [$state, $sidecar] = $this->sidecar(['fast' => 1, 'deep' => 9]);
        $unwound = [];

        $winner = Concurrent::race(static fn(): string => $state->get('s', 'fast')->key, static function () use (
            $state,
            &$unwound,
        ): array {
            try {
                return Concurrent::all(static function () use ($state, &$unwound): mixed {
                    try {
                        return $state->get('s', 'deep');
                    } finally {
                        $unwound[] = 'descendant';
                    }
                });
            } finally {
                $unwound[] = 'parent';
            }
        });

        self::assertSame('fast', $winner);
        self::assertSame(['descendant', 'parent'], $unwound, 'Descendants must unwind before their parent');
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
