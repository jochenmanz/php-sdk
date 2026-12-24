<?php

declare(strict_types=1);

namespace Dapr\Tests\Tracing;

use Dapr\Tracing\Internal\CurrentTrace;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Needs the Swoole extension, so `phpunit.xml` leaves it out; the workflow `swoole.yml` runs it. */
#[Group('swoole')]
final class SwooleTraceTest extends TestCase
{
    public function testRequestsThatOverlapLeaveNoTraceBehind(): void
    {
        $parent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $during = null;
        \Swoole\Coroutine\run(static function () use ($parent, &$during): void {
            // The first request ends while the second one is still running
            foreach ([0.01, 0.03] as $seconds) {
                \Swoole\Coroutine::create(static fn() => CurrentTrace::during(CurrentTrace::of($parent, null), static fn() => \Swoole\Coroutine::sleep($seconds)));
            }
            $during = CurrentTrace::headers();
        });

        self::assertSame(['traceparent' => $parent], $during);
        self::assertSame([], CurrentTrace::headers());
    }
}
