<?php

declare(strict_types=1);

use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\ReentrancyTokenContext;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\DaprThrowable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;

/**
 * `Concurrent::all()` and `Concurrent::race()` through the real `StateHandler`, against a sidecar whose answers arrive
 * after a chosen number of scheduler ticks.
 */
final class ConcurrentTest extends TestCase
{
    /** @var list<VirtualSidecar> keeps the weakly held tickers alive for the length of the test */
    private array $sidecars = [];

    #[\Override]
    protected function tearDown(): void
    {
        self::assertSame(0, Scheduler::get()->liveTasks(), 'no task outlives its group');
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

        self::assertSame(3, $sidecar->now, 'five calls of three ticks each finish after three ticks, not fifteen');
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
            self::fail('the failure must be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertEqualsCanonicalizing(['sibling', 'descendant', 'parent of descendant'], $unwound);
        self::assertSame(2, $sidecar->cancelled, 'both pending calls were cancelled');
        self::assertSame(0, $sidecar->inFlight());
        self::assertSame(1, $sidecar->now, 'the group did not wait for the slow calls');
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
            self::fail('the failure must be rethrown');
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
            self::fail('the failure must be rethrown');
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
            self::fail('the failure must be rethrown');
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
            self::fail('the failure must be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage(), 'the original failure wins');
        }

        self::assertSame(['cancelled', 'cleaned up'], $log, 'the group waits for the cleanup it started');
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
                            // a second call while the group is already cancelled
                            $state->get('s', 'cleanup');
                            $log[] = 'descendant cleaned up';
                        }
                    });
                } finally {
                    $log[] = 'parent unwound';
                }
            });
            self::fail('the failure must be rethrown');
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
            'the foreign call did not wait for the other client to drain',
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
        self::assertSame(['main'], $tokens->getToken(), 'a child never changes its parent token');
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

    public function testRaceReturnsTheFirstSuccessEvenWhenItIsNotTheFirstArgument(): void
    {
        [$state, $sidecar] = $this->sidecar(['slow' => 5, 'fast' => 1]);

        $winner = Concurrent::race(
            static fn(): string => $state->get('s', 'slow')->key,
            static fn(): string => $state->get('s', 'fast')->key,
        );

        self::assertSame('fast', $winner);
        self::assertSame(1, $sidecar->now, 'race returns on the first answer, not the slowest');
        self::assertSame(1, $sidecar->cancelled, 'the pending loser was cancelled');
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
        self::assertLessThan(5.0, (hrtime(true) - $started) / 1e9, 'the 60 s delay was cancelled, not waited out');
        self::assertTrue($unwound, 'the losing delay was cancelled and its finally block ran');
        self::assertSame(0, Scheduler::get()->inFlight(), 'the losing delay was dropped');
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
        self::assertSame(1, $sidecar->cancelled, 'the sibling that would have failed was cancelled first');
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
            self::fail('the failure must be rethrown');
        } catch (DaprException $failure) {
            self::assertStringContainsString('bad', $failure->getMessage());
        }

        self::assertSame(1, $sidecar->now, 'the failure ended the race at once');
        self::assertSame(1, $sidecar->cancelled, 'the sibling was cancelled');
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
                throw new \RuntimeException('cleanup failed');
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
            self::fail('the first failure must be rethrown');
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
        self::assertSame(3, $sidecar->now, 'the outer group still waits for its own sibling');
        self::assertSame(1, $sidecar->cancelled, 'only the race loser was cancelled');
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
        self::assertSame(['descendant', 'parent'], $unwound, 'descendants unwind before their parent');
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
