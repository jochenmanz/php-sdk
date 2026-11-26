<?php

use Dapr\Helpers\IntervalHelper;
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
}
