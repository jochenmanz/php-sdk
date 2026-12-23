<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DelayTest extends TestCase
{
    public function testOutsideAGroupItJustSleeps(): void
    {
        $started = hrtime(true);

        Concurrent::delay(0.05);

        self::assertGreaterThanOrEqual(0.045, (hrtime(true) - $started) / 1e9);
    }

    public function testADelayingTaskDoesNotHoldUpItsSiblings(): void
    {
        $sidecar = new VirtualSidecar(['quick' => 3]);
        Scheduler::get()->attach($sidecar);
        $started = hrtime(true);
        $elapsed = static fn(): float => (hrtime(true) - $started) / 1e9;
        $finishedAt = [];

        Concurrent::all(static function () use (&$finishedAt, $elapsed): void {
            Concurrent::delay(0.2);
            $finishedAt['delayed'] = $elapsed();
        }, static function () use ($sidecar, &$finishedAt, $elapsed): void {
            new StateHandler($sidecar)->get('s', 'quick');
            $finishedAt['sibling'] = $elapsed();
        });

        self::assertLessThan(0.1, $finishedAt['sibling'], 'Sibling should not wait for the delay');
        self::assertGreaterThanOrEqual(0.19, $finishedAt['delayed']);
        self::assertLessThan(0.4, $elapsed(), 'Delay and sibling should run concurrently');
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testAFailingSiblingInterruptsALongDelayPromptly(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        $cancelled = false;
        $unwound = false;
        $started = hrtime(true);

        try {
            Concurrent::all(
                static function () use (&$cancelled, &$unwound): void {
                    try {
                        Concurrent::delay(30.0);
                    } catch (TaskCancelled $thrown) {
                        $cancelled = true;

                        throw $thrown;
                    } finally {
                        $unwound = true;
                    }
                },
                static fn() => new StateHandler($sidecar)->get('s', 'bad'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, '30 s delay should not hold the group open');
        self::assertTrue($cancelled);
        self::assertTrue($unwound);
        self::assertSame(0, Scheduler::get()->liveTasks());
        self::assertSame(0, Scheduler::get()->inFlight(), 'Cancelled delay should be removed from the scheduler');
    }

    public function testAZeroDelayReturnsAtOnce(): void
    {
        $started = hrtime(true);

        Concurrent::delay(0.0);
        Concurrent::all(static fn() => Concurrent::delay(0.0), static fn() => Concurrent::delay(0.0));

        self::assertLessThan(0.05, (hrtime(true) - $started) / 1e9);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidDurations(): iterable
    {
        yield 'infinite' => [INF];
        yield 'negative infinite' => [-INF];
        yield 'NaN' => [NAN];
        yield 'negative' => [-1.0];
        yield 'overflowing sleep duration' => [1e300];
        yield 'exceeds microsecond int range' => [PHP_INT_MAX / 1e6 * 2];
    }

    #[DataProvider('invalidDurations')]
    public function testAnInvalidDurationIsRefusedOutsideAGroup(float $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);

        Concurrent::delay($seconds);
    }

    #[DataProvider('invalidDurations')]
    public function testAnInvalidDurationIsRefusedInsideAGroupInsteadOfKeepingItAlive(float $seconds): void
    {
        $started = hrtime(true);

        try {
            Concurrent::all(static fn() => Concurrent::delay($seconds));
            self::fail('Invalid duration must be rejected');
        } catch (InvalidArgumentException) {
        }

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
        self::assertSame(0, Scheduler::get()->liveTasks());
        self::assertSame(0, Scheduler::get()->inFlight(), 'No delay should remain pending');
    }
}
