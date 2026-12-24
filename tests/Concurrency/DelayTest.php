<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DelayTest extends TestCase
{
    public function testADelayTakesItsTimeButDoesNotHoldUpOtherTasks(): void
    {
        $started = hrtime(true);
        Concurrent::delay(0.01);
        self::assertGreaterThanOrEqual(0.01, (hrtime(true) - $started) / 1e9);

        $started = hrtime(true);
        $finished = [];
        Concurrent::all(static function () use (&$finished): void {
            Concurrent::delay(0.1);
            $finished[] = 'delayed';
        }, static function () use (&$finished): void {
            Concurrent::delay(0.0);
            $finished[] = 'sibling';
        });

        self::assertSame(['sibling', 'delayed'], $finished);
        self::assertGreaterThanOrEqual(0.1, (hrtime(true) - $started) / 1e9);
    }

    #[TestWith([INF])]
    #[TestWith([NAN])]
    #[TestWith([-1.0])]
    #[TestWith([PHP_INT_MAX / 1e6 * 2], 'more microseconds than an integer holds')]
    public function testAnInvalidDurationIsRefused(float $seconds): void
    {
        $refused = 0;
        foreach ([Concurrent::delay(...), static fn(float $seconds) => Concurrent::all(static fn() => Concurrent::delay($seconds))] as $wait) {
            try {
                $wait($seconds);
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        self::assertSame(2, $refused, 'It should be refused outside and inside a group');
        self::assertSame(0, Scheduler::get()->inFlight());
    }
}
