<?php

declare(strict_types=1);

namespace Dapr\Tests\Concurrency;

use Dapr\Client\DaprClient;
use Dapr\Client\SidecarConfig;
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
            Concurrent::delay(0.02);
            $finished[] = 'delayed';
        }, static function () use (&$finished): void {
            Concurrent::delay(0.0);
            $finished[] = 'sibling';
        });

        self::assertSame(['sibling', 'delayed'], $finished);
        self::assertGreaterThanOrEqual(0.02, (hrtime(true) - $started) / 1e9);
    }

    /** A worker waits nearly all the time. */
    public function testWaitingNeedsNearlyNoCpu(): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($silent);
        $client = DaprClient::create(new SidecarConfig('http://' . stream_socket_get_name($silent, false)));
        $waits = [
            'a delay' => [static fn() => Concurrent::delay(0.2)],
            'an answer' => [static fn(): array => $client->metadata->get()->extended, static fn() => Concurrent::delay(0.2)],
        ];

        foreach ($waits as $name => $tasks) {
            $used = self::cpuSeconds();
            Concurrent::race(...$tasks);
            self::assertLessThan(0.06, self::cpuSeconds() - $used, "{$name}: a loop without a pause would need about 0.2 seconds");
        }
    }

    private static function cpuSeconds(): float
    {
        $usage = getrusage();
        self::assertIsArray($usage);

        return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'] + (($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6);
    }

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
