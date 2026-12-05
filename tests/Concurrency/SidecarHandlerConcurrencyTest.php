<?php

declare(strict_types=1);

use Dapr\Client\Handlers\SidecarHandler;
use Dapr\Client\Handlers\StateHandler;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Mocks\VirtualSidecar;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class SidecarHandlerConcurrencyTest extends TestCase
{
    public function testACancelledHealthCheckIsNotReportedAsUnhealthy(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1, 'healthz' => 9], ['bad'], defaultLatency: 9);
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

        self::assertTrue($cancelled, 'the cancellation reached the caller of isHealthy()');
        self::assertFalse($reachedTheEnd, 'isHealthy() did not swallow it and answer false');
    }

    public function testAnUnreachableSidecarIsStillJustUnhealthy(): void
    {
        $sidecar = new VirtualSidecar(failing: ['healthz']);
        Scheduler::get()->attach($sidecar);

        self::assertFalse(new SidecarHandler($sidecar)->isHealthy());
    }

    public function testAwaitSidecarStartedNamesTheLastCauseAsPrevious(): void
    {
        $sidecar = new VirtualSidecar(failing: ['healthz']);
        Scheduler::get()->attach($sidecar);

        try {
            new SidecarHandler($sidecar)->awaitSidecarStarted(retryIntervalMs: 1, maxRetries: 3);
            self::fail('the sidecar never became healthy');
        } catch (SidecarUnavailable $failure) {
            self::assertInstanceOf(DaprException::class, $failure->getPrevious());
            self::assertStringContainsString('healthz', $failure->getPrevious()->getMessage());
        }
    }

    public function testAwaitSidecarStartedPausesBetweenPollsWithoutHoldingUpItsSiblings(): void
    {
        $events = [];
        $polls = 0;
        // the sidecar turns healthy on its third answer
        $sidecar = new VirtualSidecar(['quick' => 2], answers: static function (string $path) use (
            &$events,
            &$polls,
        ): ?array {
            if (!str_ends_with($path, '/healthz')) {
                return null;
            }
            $events[] = 'poll';

            return [++$polls < 3 ? 503 : 204, ''];
        });
        Scheduler::get()->attach($sidecar);

        Concurrent::all(
            static fn() => new SidecarHandler($sidecar)->awaitSidecarStarted(retryIntervalMs: 50, maxRetries: 5),
            static function () use ($sidecar, &$events): void {
                new StateHandler($sidecar)->get('s', 'quick');
                $events[] = 'sibling';
            },
        );

        self::assertSame(
            ['poll', 'sibling', 'poll', 'poll'],
            $events,
            'the sibling completed in the pause after the first poll; the polls went on until the sidecar was healthy',
        );
        self::assertSame(0, $sidecar->blockingWaits, 'no call was driven by a blocking wait');
    }

    public function testASubclassHookDecidesWhatReadinessMeansAndItsFailureIsTheCause(): void
    {
        $sidecar = new VirtualSidecar();
        $handler = new class($sidecar) extends SidecarHandler {
            public int $probes = 0;

            #[\Override]
            protected function probeHealth(): bool
            {
                if (++$this->probes < 3) {
                    throw new SidecarUnavailable('probe ' . $this->probes);
                }

                return true;
            }
        };

        $handler->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 5);

        self::assertSame(3, $handler->probes, 'the readiness poll asks the overridable hook');
        self::assertTrue($handler->isHealthy(), 'and so does isHealthy()');

        $never = new class($sidecar) extends SidecarHandler {
            #[\Override]
            protected function probeHealth(): bool
            {
                throw new SidecarUnavailable('still down');
            }
        };
        try {
            $never->awaitSidecarStarted(retryIntervalMs: 0, maxRetries: 2);
            self::fail('the sidecar never became healthy');
        } catch (SidecarUnavailable $failure) {
            self::assertSame('still down', $failure->getPrevious()?->getMessage(), 'the last cause is kept');
        }
    }

    public function testAFailureElsewhereInterruptsTheReadinessPollPromptly(): void
    {
        $sidecar = new VirtualSidecar(['bad' => 1], ['bad', 'healthz']);
        Scheduler::get()->attach($sidecar);
        $started = hrtime(true);

        try {
            Concurrent::all(
                static fn() => new SidecarHandler($sidecar)->awaitSidecarStarted(
                    retryIntervalMs: 30_000,
                    maxRetries: 5,
                ),
                static fn() => new StateHandler($sidecar)->get('s', 'bad'),
            );
            self::fail('the failure must be rethrown');
        } catch (DaprException) {
        }

        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, 'a 30 s pause did not hold the group');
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

        self::assertTrue($cancelled, 'the cancellation reached the caller of the shutdown handler');
        self::assertSame([], $logger->messages, 'a cancellation is not a failed shutdown');
    }
}
