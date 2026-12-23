<?php

declare(strict_types=1);

namespace Dapr\Tests\Workflow\Internal\Replay;

use Dapr\Workflow\Internal\Replay\TimerRange;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TimerRangeTest extends TestCase
{
    private const string FORMAT = 'Y-m-d\TH:i:s.u';

    #[TestWith([1.5, '2026-01-01T00:00:01.500000'])]
    #[TestWith([0.29, '2026-01-01T00:00:00.290000'])]
    #[TestWith([0.0000014, '2026-01-01T00:00:00.000001'])]
    #[TestWith([0.0000016, '2026-01-01T00:00:00.000002'])]
    #[TestWith([-1.25, '2025-12-31T23:59:58.750000'])]
    public function testFractionsOfASecondAreKeptToTheMicrosecond(float $seconds, string $expected): void
    {
        $start = new DateTimeImmutable('2026-01-01T00:00:00Z');

        self::assertSame($expected, TimerRange::after($start, $seconds)->format(self::FORMAT));
    }

    #[TestWith([INF])]
    #[TestWith([NAN])]
    #[TestWith([315_537_897_600])]
    #[TestWith([-315_537_897_600])]
    public function testADelayLongerThanTheWholeRangeIsRefused(int|float $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);
        TimerRange::after(new DateTimeImmutable('0001-01-01T00:00:00Z'), $seconds);
    }

    public function testADelayMayCoverTheWholeRange(): void
    {
        $last = TimerRange::after(new DateTimeImmutable('0001-01-01T00:00:00Z'), 315_537_897_599);

        self::assertSame('9999-12-31T23:59:59.000000', $last->format(self::FORMAT));
    }

    #[TestWith(['0001-01-01T00:00:00Z', true])]
    #[TestWith(['9999-12-31T23:59:59Z', true])]
    #[TestWith(['0000-12-31T23:59:59Z', false])]
    #[TestWith(['+10000-01-01T00:00:00Z', false])]
    public function testATimerMayFireFromTheFirstToTheLastSecondThatDaprKnows(string $time, bool $isPossible): void
    {
        if (!$isPossible) {
            $this->expectException(InvalidArgumentException::class);
        }
        TimerRange::assertContains(new DateTimeImmutable($time));
        self::assertTrue($isPossible);
    }

    #[TestWith(['2026-01-01T00:00:00.000000Z', 1, '2026-01-01T00:00:00.001000'])]
    #[TestWith(['2026-01-01T00:00:00.999999Z', 1, '2026-01-01T00:00:01.000999'])]
    #[TestWith(['2026-01-01T00:00:00.500000Z', 500, '2026-01-01T00:00:01.000000'])]
    #[TestWith(['2026-01-01T00:00:00.250000Z', 86_400_750, '2026-01-02T00:00:01.000000'])]
    #[TestWith(['9999-12-31T23:59:59.000000Z', 999, '9999-12-31T23:59:59.999000'])]
    #[TestWith(['9999-12-31T23:59:59.000000Z', 1000, null])]
    #[TestWith(['2026-01-01T00:00:00.000000Z', PHP_INT_MAX, null])]
    public function testMillisecondsAreAddedWithoutLosingAFraction(string $time, int $milliseconds, ?string $expected): void
    {
        self::assertSame(
            $expected,
            TimerRange::afterMilliseconds(new DateTimeImmutable($time), $milliseconds)?->format(self::FORMAT),
        );
    }
}
