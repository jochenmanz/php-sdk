<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Closure;
use Dapr\Client\DaprClient;
use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Fixtures\AppCallback\TopicLogger;
use Dapr\Tests\Mocks\MockTransport;
use Dapr\Tests\Mocks\VirtualSidecar;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SidecarHandlerTest extends TestCase
{
    public function testASidecarIsHealthyOnlyWhenItSaysSo(): void
    {
        $sidecar = new SidecarHandler(new MockTransport([new Response(204), new Response(500), new SidecarUnavailable('timed out')]));

        self::assertSame([true, false, false], [$sidecar->isHealthy(), $sidecar->isHealthy(), $sidecar->isHealthy()]);
    }

    public function testReadinessIsPolledUntilItIsReachedWithoutHoldingUpSiblings(): void
    {
        $events = [];
        $sidecar = new VirtualSidecar(['quick' => 2], answers: static function (string $path) use (&$events): ?array {
            if (!str_ends_with($path, '/healthz/outbound')) {
                return null;
            }
            $events[] = 'poll';

            return [count($events) < 4 ? 503 : 204, ''];
        });
        Scheduler::get()->attach($sidecar);

        Concurrent::all(
            static fn() => new SidecarHandler($sidecar)->awaitStarted(retryIntervalMs: 20, maxAttempts: 5),
            static function () use ($sidecar, &$events): void {
                new StateHandler($sidecar)->get('s', 'quick');
                $events[] = 'sibling';
            },
        );

        self::assertSame(['poll', 'sibling', 'poll', 'poll'], $events);
        self::assertSame(0, $sidecar->blockingWaits);
    }

    public function testAWaitForReadinessEndsWithItsLastProbeAndSaysWhy(): void
    {
        foreach ([2 => 2, 0 => 1] as $maxAttempts => $probes) {
            $transport = new MockTransport(array_fill(0, 3, new Response(500, [], '{"errorCode":"ERR","message":"no store"}')));
            try {
                new SidecarHandler($transport)->awaitStarted(retryIntervalMs: 0, maxAttempts: $maxAttempts);
                self::fail('The sidecar never became ready');
            } catch (SidecarUnavailable $failure) {
                self::assertStringContainsString("not become healthy after {$probes} attempts", $failure->getMessage());
                self::assertStringContainsString('no store', (string) $failure->getPrevious()?->getMessage());
            }
            self::assertCount($probes, $transport->history);
        }
    }

    public function testANegativeRetryIntervalIsRejectedWithoutRequests(): void
    {
        $this->expectException(\ValueError::class);
        new SidecarHandler(new MockTransport())->awaitStarted(retryIntervalMs: -1);
    }

    public function testAFailedShutdownIsLoggedBecausePhpIsEndingToo(): void
    {
        $logger = new TopicLogger();
        $transport = new MockTransport([new Response(500, [], '{"errorCode":"ERR","message":"still busy"}')]);

        DaprClient::over($transport, logger: $logger)->sidecar->createShutdownHandler()();

        self::assertSame('/v1.0/shutdown', $transport->lastRequest()?->getUri()->getPath());
        self::assertSame('error', $logger->records[0][0] ?? null);
        self::assertStringContainsString('still busy', $logger->records[0][2]['message']);
    }

    /** @return iterable<string, array{Closure(SidecarHandler): mixed}> */
    public static function interruptedCalls(): iterable
    {
        yield 'health' => [static fn(SidecarHandler $sidecar) => $sidecar->isHealthy()];
        yield 'readiness, in a pause' => [static fn(SidecarHandler $sidecar) => $sidecar->awaitStarted(retryIntervalMs: 30_000)];
        yield 'shutdown handler' => [static fn(SidecarHandler $sidecar) => $sidecar->createShutdownHandler()()];
    }

    /** @param Closure(SidecarHandler): mixed $call */
    #[DataProvider('interruptedCalls')]
    public function testACancellationIsNotTakenForAFailureOfTheSidecar(Closure $call): void
    {
        $sidecar = new VirtualSidecar(['bad' => 3, 'outbound' => 1], ['bad', 'outbound'], defaultLatency: 9);
        Scheduler::get()->attach($sidecar);
        $logger = new TopicLogger();
        $thrown = null;
        $started = hrtime(true);

        try {
            Concurrent::all(static function () use ($call, $sidecar, $logger, &$thrown): void {
                try {
                    $call(new SidecarHandler($sidecar, $logger));
                } catch (TaskCancelled $cancelled) {
                    throw $thrown = $cancelled;
                }
            }, static fn() => new StateHandler($sidecar)->get('s', 'bad'));
            self::fail('Expected the failure of the sibling');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertSame([], $logger->records);
        self::assertLessThan(10, (hrtime(true) - $started) / 1e9);
        self::assertSame(0, Scheduler::get()->liveTasks());
    }
}
