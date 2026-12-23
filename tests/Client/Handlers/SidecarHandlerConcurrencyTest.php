<?php

declare(strict_types=1);

namespace Dapr\Tests\Client\Handlers;

use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Tests\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class SidecarHandlerConcurrencyTest extends TestCase
{
    public function testACancelledHealthCheckIsNotReportedAsUnhealthy(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1, 'outbound' => 9], ['bad'], defaultLatency: 9);
        Scheduler::get()->attach($sidecar);
        $reachedTheEnd = false;
        $cancelled = false;

        try {
            Concurrent::all(
                static function () use ($sidecar, &$reachedTheEnd, &$cancelled): void {
                    try {
                        new SidecarHandler($sidecar)->isHealthy();
                        $reachedTheEnd = true;
                    } catch (TaskCancelled $thrown) {
                        $cancelled = true;

                        throw $thrown;
                    }
                },
                static fn() => new StateHandler($sidecar)->get('s', 'bad'),
            );
        } catch (DaprException) {
        }

        self::assertTrue($cancelled, 'Cancellation should reach the caller of isHealthy()');
        self::assertFalse($reachedTheEnd, 'isHealthy() must not swallow cancellation and return false');
    }

    public function testAnUnreachableSidecarIsStillJustUnhealthy(): void
    {
        $sidecar = new VirtualSidecar(failing: ['healthz']);
        Scheduler::get()->attach($sidecar);

        self::assertFalse(new SidecarHandler($sidecar)->isHealthy());
    }

    public function testAwaitSidecarStartedNamesTheLastCauseAsPrevious(): void
    {
        $sidecar = new VirtualSidecar(failing: ['outbound']);
        Scheduler::get()->attach($sidecar);

        try {
            new SidecarHandler($sidecar)->awaitStarted(retryIntervalMs: 1, maxAttempts: 3);
            self::fail('Expected SidecarUnavailable when sidecar never becomes healthy');
        } catch (SidecarUnavailable $failure) {
            self::assertInstanceOf(DaprException::class, $failure->getPrevious());
            self::assertStringContainsString('outbound', $failure->getPrevious()->getMessage());
        }
    }

    public function testAwaitSidecarStartedPausesBetweenPollsWithoutHoldingUpItsSiblings(): void
    {
        $events = [];
        $polls = 0;
        $sidecar = new VirtualSidecar(['quick' => 2], answers: static function (string $path) use (
            &$events,
            &$polls,
        ): ?array {
            if (!str_ends_with($path, '/healthz/outbound')) {
                return null;
            }
            $events[] = 'poll';

            return [++$polls < 3 ? 503 : 204, ''];
        });
        Scheduler::get()->attach($sidecar);

        Concurrent::all(
            static fn() => new SidecarHandler($sidecar)->awaitStarted(retryIntervalMs: 50, maxAttempts: 5),
            static function () use ($sidecar, &$events): void {
                new StateHandler($sidecar)->get('s', 'quick');
                $events[] = 'sibling';
            },
        );

        self::assertSame(
            ['poll', 'sibling', 'poll', 'poll'],
            $events,
            'Sibling should complete during the poll interval while polling continues until healthy',
        );
        self::assertSame(0, $sidecar->blockingWaits, 'No call should block');
    }

    public function testASubclassHookDecidesWhatReadinessMeansAndItsFailureIsTheCause(): void
    {
        $sidecar = new VirtualSidecar();
        $handler = new class($sidecar) extends SidecarHandler {
            public int $probes = 0;

            #[\Override]
            protected function probeHealth(string $path): bool
            {
                if (++$this->probes < 3) {
                    throw new SidecarUnavailable('probe ' . $this->probes);
                }

                return true;
            }
        };

        $handler->awaitStarted(retryIntervalMs: 0, maxAttempts: 5);

        self::assertSame(3, $handler->probes, 'Readiness poll should invoke the overridable hook');
        self::assertTrue($handler->isHealthy(), 'isHealthy() should invoke the overridable hook');

        $never = new class($sidecar) extends SidecarHandler {
            #[\Override]
            protected function probeHealth(string $path): bool
            {
                throw new SidecarUnavailable('still down');
            }
        };
        try {
            $never->awaitStarted(retryIntervalMs: 0, maxAttempts: 2);
            self::fail('Expected SidecarUnavailable when sidecar never becomes healthy');
        } catch (SidecarUnavailable $failure) {
            self::assertSame('still down', $failure->getPrevious()?->getMessage(), 'Last cause should be preserved');
        }
    }

    public function testAFailureElsewhereInterruptsTheReadinessPollPromptly(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad', 'outbound']);
        Scheduler::get()->attach($sidecar);
        $started = hrtime(true);

        try {
            Concurrent::all(
                static fn() => new SidecarHandler($sidecar)->awaitStarted(
                    retryIntervalMs: 30_000,
                    maxAttempts: 5,
                ),
                static fn() => new StateHandler($sidecar)->get('s', 'bad'),
            );
            self::fail('Expected failure to be rethrown');
        } catch (DaprException) {
        }

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, '30 s poll interval should not hold the group open');
        self::assertSame(0, Scheduler::get()->liveTasks());
    }

    public function testTheShutdownHandlerLogsAFailureInsteadOfThrowing(): void
    {
        $sidecar = new VirtualSidecar(failing: ['shutdown']);
        Scheduler::get()->attach($sidecar);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = "{$level}: " . $message;
            }
        };

        $handler = new SidecarHandler($sidecar, $logger)->createShutdownHandler();
        $handler();

        self::assertCount(1, $logger->messages);
        self::assertStringStartsWith('error:', $logger->messages[0]);
    }

    public function testACancelledShutdownReachesTheCallerInsteadOfBeingLogged(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1, 'shutdown' => 9], ['bad']);
        Scheduler::get()->attach($sidecar);
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = "{$level}: " . $message;
            }
        };
        $shutdown = new SidecarHandler($sidecar, $logger)->createShutdownHandler();
        $cancelled = false;

        try {
            Concurrent::all(static function () use ($shutdown, &$cancelled): void {
                try {
                    $shutdown();
                } catch (TaskCancelled $thrown) {
                    $cancelled = true;

                    throw $thrown;
                }
            }, static fn() => new StateHandler($sidecar)->get('s', 'bad'));
        } catch (DaprException) {
        }

        self::assertTrue($cancelled, 'Cancellation should reach the caller of the shutdown handler');
        self::assertSame([], $logger->messages, 'Cancellation must not be logged as a failed shutdown');
    }
}
