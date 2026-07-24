<?php

use Dapr\Formats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormatTest extends TestCase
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

    /**
     * @param $actual
     * @param $expected
     */
    #[DataProvider('getDateIntervals')]
    public function testNormalizeInterval($actual, $expected)
    {
        $this->assertSame($expected, Formats::normalizeInterval($actual));
    }

    public function testYears()
    {
        $this->expectException(LogicException::class);
        Formats::normalizeInterval(new DateInterval('P1Y'));
    }

    public function testMonths()
    {
        $this->expectException(LogicException::class);
        Formats::normalizeInterval(new DateInterval('P1M'));
    }

    /**
     * @param $expected
     * @param $actual
     *
     * @throws Exception
     */
    #[DataProvider('getDateIntervals')]
    public function testFromDapr(?DateInterval $expected, $actual)
    {
        $converted = Formats::fromDaprInterval($actual);
        if ($expected && $converted->h === 72) {
            $this->assertSame(3, $expected->d);
        } else {
            $this->assertEquals($expected, $converted);
        }
    }
}
