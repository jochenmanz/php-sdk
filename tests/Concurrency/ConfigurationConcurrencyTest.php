<?php

declare(strict_types=1);

use Dapr\Client\ConfigurationSubscription;
use Dapr\Client\Handlers\ConfigurationHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Client\Transport\GuzzleTransport;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\ConfigurationStreamUnsupported;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class ConfigurationConcurrencyTest extends TestCase
{
    public function testAFiniteRegistrationIsUnsubscribedByAPromiseChainNotANestedWait(): void
    {
        // Dapr 1.19 responds to subscribe with a finite JSON registration; each call takes two ticks.
        $sidecar = new VirtualSidecar(defaultLatency: 2, answers: static fn(string $path): ?array => (
            str_ends_with($path, '/subscribe') ? [200, '{"id":"sub-1"}', ['Content-Type' => 'application/json']] : null
        ));
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $outcomes = [];
        $subscribe = static function () use ($handler, &$outcomes): void {
            try {
                $handler->subscribe('config', static fn() => null);
            } catch (ConfigurationStreamUnsupported $unsupported) {
                $outcomes[] = $unsupported;
            }
        };

        Concurrent::all($subscribe, $subscribe);

        self::assertCount(2, $outcomes);
        foreach ($outcomes as $unsupported) {
            self::assertSame('sub-1', $unsupported->subscriptionId);
            self::assertTrue($unsupported->cleanedUp, 'Registration should be unsubscribed');
        }
        self::assertSame(
            4,
            $sidecar->now,
            'Both tasks should subscribe and unsubscribe concurrently (4 ticks, not 8)',
        );
        self::assertCount(4, $sidecar->requested);
    }

    public function testTheUnsubscribeOfAFiniteRegistrationLetsASiblingRunMeanwhile(): void
    {
        $sidecar = $this->finiteRegistrationSidecar(['subscribe' => 2, 'unsubscribe' => 6, 'w' => 3]);
        $handler = new ConfigurationHandler($sidecar);
        $siblingDoneAt = null;
        $cleanedUp = null;

        Concurrent::all(static function () use ($handler, &$cleanedUp): void {
            try {
                $handler->subscribe('config', static fn() => null);
            } catch (ConfigurationStreamUnsupported $unsupported) {
                $cleanedUp = $unsupported->cleanedUp;
            }
        }, static function () use ($sidecar, &$siblingDoneAt): void {
            new StateHandler($sidecar)->get('s', 'w');
            $siblingDoneAt = $sidecar->now;
        });

        self::assertSame(
            3,
            $siblingDoneAt,
            'Sibling should resume on its own response without waiting for unsubscribe',
        );
        self::assertTrue($cleanedUp);
        self::assertSame(0, $sidecar->blockingWaits, 'No call should block');
    }

    public function testACancellationWhileTheFiniteRegistrationIsBeingUnsubscribedReachesTheTask(): void
    {
        $sidecar = $this->finiteRegistrationSidecar(['subscribe' => 2, 'unsubscribe' => 9, 'bad' => 4], ['bad']);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            Concurrent::all(static function () use ($handler, &$thrown): void {
                try {
                    $handler->subscribe('config', static fn() => null);
                } catch (\Throwable $failure) {
                    $thrown = $failure;

                    throw $failure;
                }
            }, static fn() => new StateHandler($sidecar)->get('s', 'bad'));
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(
            TaskCancelled::class,
            $thrown,
            'TaskCancelled must not be wrapped in ConfigurationStreamUnsupported',
        );
        self::assertSame(4, $sidecar->now, 'Group should not wait for pending unsubscribe');
        self::assertSame(1, $sidecar->cancelled, 'Pending unsubscribe should be cancelled');
    }

    public function testACancellationAfterTheRegistrationAnswerStillUnsubscribesIt(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            // the failing sibling comes first, so its failure is delivered before the registration's answer is read
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertNull(
            $thrown->orphanedSubscription,
            'Cleanup succeeded; no orphaned subscription should remain',
        );
        self::assertSame(['bad', 'subscribe', 'unsubscribe'], $sidecar->requested);
        self::assertStringContainsString('/sub-1/unsubscribe', $this->lastPath($sidecar));
    }

    public function testAFailedCleanupAfterACancellationKeepsTheSubscriptionIdForRecovery(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1], ['bad', 'unsubscribe']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertEquals(new ConfigurationSubscription('config', 'sub-1'), $thrown->orphanedSubscription);
        self::assertInstanceOf(DaprException::class, $thrown->getPrevious());
    }

    public function testAnUnconfirmedCleanupAfterACancellationKeepsTheSubscriptionIdForRecovery(): void
    {
        $sidecar = new VirtualSidecar(
            ['subscribe' => 2, 'bad' => 2, 'unsubscribe' => 1],
            ['bad'],
            answers: static fn(string $path): ?array => str_ends_with($path, '/unsubscribe') ? [200, '{"ok":false}'] : null,
        );
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);
        $thrown = null;

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static function () use (
                $handler,
                &$thrown,
            ): void {
                try {
                    $handler->register('config', ['key']);
                } catch (TaskCancelled $cancelled) {
                    $thrown = $cancelled;

                    throw $cancelled;
                }
            });
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertInstanceOf(TaskCancelled::class, $thrown);
        self::assertEquals(new ConfigurationSubscription('config', 'sub-1'), $thrown->orphanedSubscription);
        self::assertInstanceOf(DaprException::class, $thrown->getPrevious());
    }

    public function testACancellationWhileTheRegistrationIsPendingSendsNoUnsubscribe(): void
    {
        $sidecar = new VirtualSidecar(['subscribe' => 9, 'bad' => 1], ['bad']);
        Scheduler::get()->attach($sidecar);
        $handler = new ConfigurationHandler($sidecar);

        try {
            Concurrent::all(static fn() => new StateHandler($sidecar)->get('s', 'bad'), static fn() => $handler->register(
                'config',
                ['key'],
            ));
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertSame(
            ['bad', 'subscribe'],
            $sidecar->requested,
            'Unsubscribe must not be sent when registration outcome is unknown',
        );
    }

    /**
     * @param array<string, int> $latency
     * @param list<string> $failing
     */
    private function finiteRegistrationSidecar(array $latency, array $failing = []): VirtualSidecar
    {
        $sidecar = new VirtualSidecar($latency, $failing, answers: static fn(string $path): ?array => (
            str_ends_with($path, '/subscribe') ? [200, '{"id":"sub-1"}', ['Content-Type' => 'application/json']] : null
        ));
        Scheduler::get()->attach($sidecar);

        return $sidecar;
    }

    private function lastPath(VirtualSidecar $sidecar): string
    {
        return $sidecar->paths[array_key_last($sidecar->paths)] ?? '';
    }

    public function testASubscriptionStreamStillWorksInsideAGroupButBlocksIt(): void
    {
        $sse = "data: {\"id\":\"1\",\"items\":{}}\n\ndata: {\"id\":\"2\",\"items\":{}}\n\n";
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sse),
            new Response(200, [], '{"ok":true}'),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock), GuzzleTransport::POLLED_OPTION => true]);
        $handler = new ConfigurationHandler(new GuzzleTransport($client));
        $events = [];

        Concurrent::all(static function () use ($handler, &$events): void {
            $handler->subscribe('config', static function ($event, $stream) use (&$events): void {
                $events[] = $event->id;
                if (count($events) === 2) {
                    $stream->stop();
                }
            });
        });

        self::assertSame(['1', '2'], $events);
    }
}
