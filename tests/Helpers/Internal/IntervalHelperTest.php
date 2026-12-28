<?php

declare(strict_types=1);

namespace Dapr\Tests\Helpers\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Reminder;
use Dapr\Client\DaprClient;
use Dapr\Exceptions\MalformedResponse;
use Dapr\Tests\Mocks\MockTransport;
use DateInterval;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** The intervals that Dapr gets and returns, for which the reminders of actors stand here. */
class IntervalHelperTest extends TestCase
{
    #[TestWith(['PT1S', '0h0m1s0us'])]
    #[TestWith(['P45DT10M', '1080h10m0s0us'], 'days, whatever the length of a month')]
    #[TestWith(['PT90M', '1h30m0s0us'])]
    public function testDaprGetsAnIntervalAsAGoDuration(string $interval, string $sent): void
    {
        $transport = new MockTransport([new Response(204)]);

        $this->register($transport, new DateInterval($interval));

        self::assertSame($sent, json_decode((string) $transport->lastRequest()?->getBody(), true)['dueTime']);
    }

    public function testDaprGetsFractionsOfASecond(): void
    {
        $transport = new MockTransport([new Response(204)]);
        $interval = new DateInterval('PT1S');
        $interval->f = 0.5;

        $this->register($transport, $interval);

        self::assertSame(
            '0h0m1s500000us',
            json_decode((string) $transport->lastRequest()?->getBody(), true)['dueTime'],
        );
    }

    /** @return iterable<string, array{DateInterval, class-string<\Throwable>}> */
    public static function intervalsWithoutAFixedLength(): iterable
    {
        yield 'years' => [new DateInterval('P1Y'), \LogicException::class];
        yield 'months' => [new DateInterval('P1M'), \LogicException::class];
        $negative = new DateInterval('PT5S');
        $negative->invert = 1;
        yield 'negative' => [$negative, \InvalidArgumentException::class];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('intervalsWithoutAFixedLength')]
    public function testAnIntervalThatDaprCannotKeepIsRefused(DateInterval $interval, string $refusal): void
    {
        $this->expectException($refusal);
        $this->register(new MockTransport([new Response(204)]), $interval);
    }

    /** @return iterable<string, array{string, array{int, int, int, float}}> */
    public static function durations(): iterable
    {
        yield 'hours stay hours' => ['72h10m0s', [72, 10, 0, 0.0]];
        yield 'schedule' => ['@every 1m0s', [0, 1, 0, 0.0]];
        yield 'milliseconds' => ['1h30m500ms', [1, 30, 0, 0.5]];
        yield 'fraction of an hour' => ['1.51h', [1, 30, 36, 0.0]];
        yield 'rounded up to a second' => ['1m0.9999999s', [0, 1, 1, 0.0]];
        yield 'nanoseconds' => ['999999999ns', [0, 0, 1, 0.0]];
        yield 'bare zero' => ['0', [0, 0, 0, 0.0]];
        yield 'leading plus' => ['+5s', [0, 0, 5, 0.0]];
        yield 'no digit before the point' => ['.5s', [0, 0, 0, 0.5]];
        yield 'Greek mu' => ["7\u{03BC}s", [0, 0, 0, 0.000007]];
        yield 'ISO 8601' => ['PT1H5S', [1, 0, 5, 0.0]];
    }

    /** @param array{int, int, int, float} $expected */
    #[DataProvider('durations')]
    public function testDaprsDurationsAreRead(string $duration, array $expected): void
    {
        $period = $this->read($duration)?->period;

        self::assertSame($expected, [$period?->h, $period?->i, $period?->s, $period?->f]);
    }

    public function testTheNumberOfRepetitionsIsRead(): void
    {
        $reminder = $this->read('R3/PT5S');

        self::assertSame([3, 5], [$reminder?->repetitions, $reminder?->period?->s]);
        self::assertSame(-1, $this->read('5s')?->repetitions);
        self::assertNull($this->read('')?->period);
    }

    #[TestWith(['5'])]
    #[TestWith(['5 seconds'])]
    #[TestWith(['++5s'])]
    #[TestWith(['.s'])]
    #[TestWith(['Pxx'])]
    public function testABrokenDurationIsRefused(string $duration): void
    {
        $this->expectException(MalformedResponse::class);
        $this->read($duration);
    }

    #[TestWith(['2026-13-45T00:00:00Z'])]
    #[TestWith(['-soon'])]
    #[TestWith(['-5'])]
    public function testABrokenDueTimeIsRefused(string $dueTime): void
    {
        $transport = new MockTransport([new Response(200, body: json_encode(['dueTime' => $dueTime]))]);

        $this->expectException(MalformedResponse::class);
        DaprClient::over($transport)->actor->getReminder(new ActorReference('i', 'T'), 'r');
    }

    private function register(MockTransport $transport, DateInterval $dueTime): void
    {
        DaprClient::over($transport)->actor->createReminder(new ActorReference('i', 'T'), new Reminder('r', $dueTime));
    }

    private function read(string $period): ?Reminder
    {
        $transport = new MockTransport([new Response(200, body: json_encode(['period' => $period]))]);

        return DaprClient::over($transport)->actor->getReminder(new ActorReference('i', 'T'), 'r');
    }
}
