<?php

declare(strict_types=1);

namespace Dapr\Tests;

use Dapr\Workflow\Runtime\NonRetriableException;
use Dapr\Workflow\Runtime\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testDurationsAndCappedBackoff(): void
    {
        $policy = new RetryPolicy(6, 1, 2, 5, new \DateInterval('PT30S'));
        self::assertSame([1000, 2000, 4000, 5000, 5000], array_map($policy->delay(...), [1, 2, 3, 4, 5]));
        self::assertSame(30_000, $policy->retryTimeout);
        self::assertSame(1234, new RetryPolicy(2, 1.2349)->firstRetryInterval);
        self::assertSame(0, new RetryPolicy(2, 0.0001)->firstRetryInterval);
        $interval = new \DateInterval('P1DT2H3M4S');
        // @mago-expect analysis:invalid-property-write — PHP exposes DateInterval::f as writable
        $interval->f = 0.5678;
        self::assertSame(93_784_567, new RetryPolicy(2, $interval)->firstRetryInterval);
        self::assertSame(PHP_INT_MAX, new RetryPolicy(100, 1, 1e100)->delay(99));
    }

    public function testInvalidPolicies(): void
    {
        $inverted = new \DateInterval('PT1S');
        // @mago-expect analysis:invalid-property-write — PHP exposes DateInterval::invert as writable
        $inverted->invert = 1;
        foreach ([
            [0, 1], [1, 0], [1, -1], [1, INF], [1, NAN], [1, 1, 0.9], [1, 1, INF],
            [1, 1, 1, 0], [1, 1, 1, null, -1], [1, new \DateInterval('P1Y')],
            [1, new \DateInterval('P1M')], [1, $inverted],
        ] as $arguments) {
            try {
                new RetryPolicy(...$arguments);
                self::fail('Invalid policy accepted.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testNonRetriableExceptionIsRuntimeException(): void
    {
        self::assertInstanceOf(\RuntimeException::class, new NonRetriableException('stop'));
    }
}
