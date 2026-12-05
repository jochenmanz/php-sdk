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

    public function testAwaitSidecarStartedWaitsWithoutHoldingUpItsSiblings(): void
    {
        $sidecar = new VirtualSidecar(['quick' => 2], failing: ['healthz']);
        Scheduler::get()->attach($sidecar);
        $started = hrtime(true);
        $siblingDoneAt = null;

        try {
            Concurrent::all(
                static fn() => new SidecarHandler($sidecar)->awaitSidecarStarted(retryIntervalMs: 100, maxRetries: 3),
                static function () use ($sidecar, $started, &$siblingDoneAt): void {
                    new StateHandler($sidecar)->get('s', 'quick');
                    $siblingDoneAt = (hrtime(true) - $started) / 1e9;
                },
            );
            self::fail('the sidecar never became healthy');
        } catch (SidecarUnavailable) {
        }

        self::assertLessThan(0.05, $siblingDoneAt, 'the sibling did not wait for the polling to end');
        self::assertGreaterThan(0.25, (hrtime(true) - $started) / 1e9, 'three polls with a 0.1 s pause each');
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
}
