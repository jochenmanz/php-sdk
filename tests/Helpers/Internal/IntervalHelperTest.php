<?php

declare(strict_types=1);

namespace Dapr\Tests\Helpers\Internal;

use Dapr\Helpers\Internal\IntervalHelper;
use Dapr\Helpers\Internal\Iso8601Interval;
use DateInterval;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IntervalHelperTest extends TestCase
{
    public static function getDateIntervals(): array
    {
        return [
            [new DateInterval('PT1S'), '0h0m1s0us'],
            [new DateInterval('PT1M'), '0h1m0s0us'],
            [null, ''],
            [new DateInterval('P3DT10M'), '72h10m0s0us'],
        ];
    }

    #[DataProvider('getDateIntervals')]
    public function testNormalizeInterval($actual, $expected)
    {
        $this->assertSame($expected, IntervalHelper::normalizeInterval($actual));
    }

    public function testYears()
    {
        $this->expectException(LogicException::class);
        IntervalHelper::normalizeInterval(new DateInterval('P1Y'));
    }

    public function testMonths()
    {
        $this->expectException(LogicException::class);
        IntervalHelper::normalizeInterval(new DateInterval('P1M'));
    }

    #[DataProvider('getDateIntervals')]
    public function testFromDapr(?DateInterval $expected, $actual)
    {
        $converted = IntervalHelper::fromDaprInterval($actual);
        if ($expected && $converted->h === 72) {
            $this->assertSame(3, $expected->d);
            $this->assertSame(0, $converted->d);
            $this->assertSame(72, $converted->h);
            $this->assertSame(10, $converted->i);
            $this->assertSame(0, $converted->s);
        } else {
            $this->assertEquals($expected, $converted);
        }
    }

    public function testFromDaprReadsSubSecondUnitsAndFractions(): void
    {
        $interval = IntervalHelper::fromDaprInterval('1h30m500ms');

        self::assertSame([1, 30, 0], [$interval->h, $interval->i, $interval->s]);
        self::assertEqualsWithDelta(0.5, $interval->f, 1e-9);
        self::assertSame('0h1m30s0us', IntervalHelper::normalizeInterval(IntervalHelper::fromDaprInterval('1.5m')));
    }

    #[DataProvider('goDurationSpellings')]
    public function testFromDaprReadsEverySpellingGoAccepts(string $duration, string $expected): void
    {
        self::assertSame($expected, IntervalHelper::normalizeInterval(IntervalHelper::fromDaprInterval($duration)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function goDurationSpellings(): iterable
    {
        yield 'a bare zero' => ['0', '0h0m0s0us'];
        yield 'a leading plus' => ['+5s', '0h0m5s0us'];
        yield 'no digit before the point' => ['.5s', '0h0m0s500000us'];
        yield 'no digit after the point' => ['5.s', '0h0m5s0us'];
        yield 'the Greek mu' => ["7\u{03BC}s", '0h0m0s7us'];
    }

    #[DataProvider('unreadableDurations')]
    public function testFromDaprRejectsABrokenDuration(string $duration): void
    {
        $this->expectException(InvalidArgumentException::class);

        IntervalHelper::fromDaprInterval($duration);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableDurations(): iterable
    {
        yield 'number without unit' => ['5'];
        yield 'sign without value' => ['+'];
        yield 'repeated sign' => ['++5s'];
        yield 'decimal point without digits' => ['.s'];
        yield 'truncated ISO duration' => ['Pxx'];
    }

    public function testFromDaprReadsARepeatingIsoInterval(): void
    {
        $interval = IntervalHelper::fromDaprInterval('R3/PT5S');

        self::assertSame(5, $interval->s);
        self::assertSame(3, IntervalHelper::repetitionsOf('R3/PT5S'));
        self::assertNull(IntervalHelper::repetitionsOf('0h0m5s0us'));
    }

    public function testFromDaprRejectsTextThatIsNoInterval(): void
    {
        $this->expectException(InvalidArgumentException::class);

        IntervalHelper::fromDaprInterval('5 seconds');
    }

    public function testFromDaprCarriesASubSecondFractionThatRoundsToAWholeSecond(): void
    {
        self::assertSame('0h0m1s0us', IntervalHelper::normalizeInterval(IntervalHelper::fromDaprInterval('999999999ns')));
        self::assertSame('0h1m1s0us', IntervalHelper::normalizeInterval(IntervalHelper::fromDaprInterval('1m0.9999999s')));
        self::assertSame('0h0m0s250000us', IntervalHelper::normalizeInterval(IntervalHelper::fromDaprInterval('250ms')));
    }

    public function testNormalizeDoesNotDependOnTodaysDate(): void
    {
        self::assertSame('1080h0m0s0us', IntervalHelper::normalizeInterval(new DateInterval('P45D')));
        self::assertSame('1000h0m0s0us', IntervalHelper::normalizeInterval(new DateInterval('PT1000H')));
        self::assertSame('24h0m0s0us', IntervalHelper::normalizeInterval(new DateInterval('PT24H')));
    }

    public function testANegativeIntervalIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        IntervalHelper::normalizeInterval(Iso8601Interval::parse('-PT5S'));
    }
}
