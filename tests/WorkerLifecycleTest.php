<?php

declare(strict_types=1);

use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Workflow\Runtime\ReconnectBackoff;
use Dapr\Workflow\Runtime\Registry;
use Dapr\Workflow\Runtime\TaskHubGrpcWorker;
use Dapr\Workflow\Runtime\WorkflowRuntime;
use PHPUnit\Framework\TestCase;

/**
 * Plays the sidecar's streams from a script: each entry is how many milliseconds a stream stayed up before it dropped
 * with an error, the error a stream fails with at once, 'clean' for a normal stream end, or null to stop the worker.
 */
final class ScriptedWorker extends TaskHubGrpcWorker
{
    public int $connects = 0;
    public int $hellos = 0;
    public int $streams = 0;
    /** @var list<int> */
    public array $retryCounts = [];
    public bool $stopWhileConnecting = false;
    public ?\Closure $duringStream = null;

    /** @var list<int|Throwable|'clean'|null> */
    public array $script = [];

    private int $clockMs = 0;

    #[\Override]
    protected function initializeClient(): void
    {
        ++$this->connects;
        if ($this->stopWhileConnecting) {
            $this->stop();
        }
    }

    #[\Override]
    protected function releaseClient(): void {}

    #[\Override]
    protected function hello(): void
    {
        ++$this->hellos;
    }

    #[\Override]
    protected function retryDelayMs(int $retryCount): int
    {
        $this->retryCounts[] = $retryCount;

        return 0;
    }

    #[\Override]
    protected function monotonicMs(): int
    {
        return $this->clockMs;
    }

    #[\Override]
    protected function getWorkItems(Registry $registry): void
    {
        ++$this->streams;
        if ($this->duringStream !== null) {
            ($this->duringStream)($this);
        }

        $upMs = array_shift($this->script);
        if ($upMs === null) {
            $this->stop();

            return;
        }
        if ($upMs instanceof Throwable) {
            throw $upMs;
        }
        if ($upMs === 'clean') {
            return;
        }

        $this->clockMs += $upMs;
        throw new RuntimeException('stream dropped');
    }
}

/** A logger that hands every info record to a callback, so a test can act while the worker logs. */
final class WorkerLogHook extends \Psr\Log\AbstractLogger
{
    public ?\Closure $onInfo = null;

    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level === \Psr\Log\LogLevel::INFO && $this->onInfo !== null) {
            ($this->onInfo)((string) $message);
        }
    }
}

class WorkerLifecycleTest extends TestCase
{
    private const int QUICK = 100;

    public function testQuickFailuresStillGiveUpAfterFive(): void
    {
        $worker = new ScriptedWorker();
        $worker->script = array_fill(0, 6, self::QUICK);

        try {
            $worker->start(new Registry());
            self::fail('Five quick failures in a row must end the run');
        } catch (RuntimeException $failure) {
            self::assertSame('stream dropped', $failure->getMessage());
        }

        self::assertSame(5, $worker->streams);
    }

    public function testStableConnectionStartsANewFailureStreak(): void
    {
        $worker = new ScriptedWorker();
        // A worker that serves for a minute and a half between sidecar restarts lives through any number of them.
        $worker->script = [...array_fill(0, 8, 90_000), null];

        $worker->start(new Registry());

        self::assertSame(9, $worker->streams);
    }

    public function testConnectionThatBarelyMissedTheThresholdCountsAsAFailure(): void
    {
        $worker = new ScriptedWorker();
        $worker->script = array_fill(0, 6, 59_999);

        $this->expectException(RuntimeException::class);
        $worker->start(new Registry());
    }

    /** @return iterable<string, array{int}> */
    public static function credentialRejections(): iterable
    {
        // Dapr 1.19 answers a missing or wrong API token with UNAUTHENTICATED; PERMISSION_DENIED is its authorization
        // counterpart. Neither changes by reconnecting.
        yield 'unauthenticated' => [16];
        yield 'permission denied' => [7];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('credentialRejections')]
    public function testCredentialRejectionEndsTheRunWithoutAReconnectDelay(int $code): void
    {
        $rejection = new GrpcException($code, 'Unauthorized');
        $worker = new ScriptedWorker();
        $worker->script = [$rejection, null];

        try {
            $worker->start(new Registry());
            self::fail('A rejected credential must end the run');
        } catch (GrpcException $failure) {
            self::assertSame($rejection, $failure);
        }

        self::assertSame(1, $worker->streams);
        self::assertSame([], $worker->retryCounts);
    }

    public function testCredentialRejectionAfterTransientFailuresStillEndsTheRunAtOnce(): void
    {
        $worker = new ScriptedWorker();
        $worker->script = [new GrpcException(14, 'unavailable'), new GrpcException(16, 'Unauthorized'), null];

        $this->expectExceptionObject(new GrpcException(16, 'Unauthorized'));
        try {
            $worker->start(new Registry());
        } finally {
            self::assertSame(2, $worker->streams);
            self::assertSame([1], $worker->retryCounts);
        }
    }

    /** @return iterable<string, array{Throwable}> */
    public static function transientDisconnects(): iterable
    {
        yield 'unavailable' => [new GrpcException(14, 'connection reset')];
        yield 'deadline exceeded' => [new GrpcException(4, 'deadline exceeded')];
        yield 'unknown' => [new GrpcException(2, 'Unknown gRPC failure')];
        yield 'not a gRPC status' => [new RuntimeException('stream dropped')];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transientDisconnects')]
    public function testTransientDisconnectReconnectsAfterADelay(Throwable $disconnect): void
    {
        $worker = new ScriptedWorker();
        $worker->script = [$disconnect, null];

        $worker->start(new Registry());

        self::assertSame(2, $worker->hellos);
        self::assertSame(2, $worker->streams);
        self::assertSame([1], $worker->retryCounts);
    }

    public function testStreamFailureDuringStopDoesNotBackOff(): void
    {
        $worker = new ScriptedWorker();
        $worker->script = [new RuntimeException('stream disconnected during shutdown')];
        $worker->duringStream = static fn(ScriptedWorker $running) => $running->stop();

        $worker->start(new Registry());

        self::assertSame([], $worker->retryCounts);
        self::assertSame(1, $worker->streams);
    }

    public function testCleanStreamEndResetsTheStreak(): void
    {
        $worker = new ScriptedWorker();
        $worker->script = [...array_fill(0, 4, self::QUICK), 'clean', self::QUICK, null];

        $worker->start(new Registry());

        self::assertSame(7, $worker->streams);
        self::assertSame([1, 2, 3, 4, 1], $worker->retryCounts);
    }

    public function testStopBeforeStartCancelsTheNextStartWithoutConnectingOrFreezingTheRegistry(): void
    {
        $worker = new ScriptedWorker();
        $registry = new Registry();
        $worker->stop();

        $worker->start($registry);

        self::assertSame(0, $worker->connects);
        self::assertSame(0, $worker->streams);
        self::assertFalse($registry->isFrozen());
    }

    public function testThePendingStopCancelsOnlyOneStart(): void
    {
        $worker = new ScriptedWorker();
        $worker->stop();
        $worker->start(new Registry());

        $worker->start(new Registry());

        self::assertSame(1, $worker->connects);
    }

    public function testRepeatedStopsWhileIdleStillCancelOnlyOneStart(): void
    {
        $worker = new ScriptedWorker();
        $worker->stop();
        $worker->stop();
        $worker->start(new Registry());

        $worker->start(new Registry());

        self::assertSame(1, $worker->connects);
        self::assertSame(1, $worker->streams);
    }

    public function testStopDuringTheStartLogCancelsTheStart(): void
    {
        $logger = new WorkerLogHook();
        $worker = new ScriptedWorker(logger: $logger);
        $registry = new Registry();
        $logger->onInfo = static function (string $message) use ($worker): void {
            if ($message === 'Starting workflow worker') {
                $worker->stop();
            }
        };

        $worker->start($registry);

        self::assertSame(0, $worker->hellos, 'the stop request must not be erased by the start');
        self::assertSame(0, $worker->streams);
        self::assertFalse($registry->isFrozen());

        $logger->onInfo = null;
        $worker->start(new Registry());
        self::assertSame(1, $worker->streams, 'and the worker serves again afterwards');
    }

    public function testFailingStartLogLeavesTheWorkerIdle(): void
    {
        $logger = new WorkerLogHook();
        $worker = new ScriptedWorker(logger: $logger);
        $logger->onInfo = static function (string $message): void {
            if ($message === 'Starting workflow worker') {
                throw new RuntimeException('logger down');
            }
        };

        try {
            $worker->start(new Registry());
            self::fail('The logger failure must reach the caller');
        } catch (RuntimeException $failure) {
            self::assertSame('logger down', $failure->getMessage());
        }

        $logger->onInfo = null;
        $worker->start(new Registry());
        self::assertSame(1, $worker->streams, 'a start that failed in the log is not stuck running');
    }

    public function testWorkerServesAgainAfterItStopped(): void
    {
        $worker = new ScriptedWorker();
        $worker->start(new Registry());

        $worker->start(new Registry());

        self::assertSame(2, $worker->streams);
    }

    public function testStartWhileTheWorkerRunsIsRejected(): void
    {
        $worker = new ScriptedWorker();
        $rejection = null;
        $worker->duringStream = static function (ScriptedWorker $worker) use (&$rejection): void {
            try {
                $worker->start(new Registry());
            } catch (IllegalStateTransition $transition) {
                $rejection = $transition->getMessage();
            }
        };

        $worker->start(new Registry());

        self::assertStringContainsString('start while Running', (string) $rejection);
        self::assertSame(1, $worker->connects, 'the nested start must not reconnect');
    }

    public function testStopDuringConnectNeverEntersTheLoop(): void
    {
        $worker = new ScriptedWorker();
        $worker->stopWhileConnecting = true;

        $worker->start(new Registry());

        self::assertSame(0, $worker->streams);

        $worker->stopWhileConnecting = false;
        $worker->start(new Registry());
        self::assertSame(1, $worker->streams, 'and the worker is startable again afterwards');
    }

    public function testWorkerThatServedOneRuntimeServesTheNext(): void
    {
        $worker = new ScriptedWorker();
        $first = new WorkflowRuntime(worker: $worker);
        $first->start();

        $second = new WorkflowRuntime(worker: $worker);
        $second->start();

        self::assertSame(2, $worker->streams);
        self::assertTrue($second->getRegistry()->isFrozen());
    }

    public function testBackoffCountsFailuresUntilTheLimit(): void
    {
        $backoff = new ReconnectBackoff(limit: 3, stableAfterMs: 1_000);

        self::assertSame(1, $backoff->failed(upForMs: 0));
        self::assertFalse($backoff->exhausted());
        self::assertSame(2, $backoff->failed(upForMs: 999));
        self::assertSame(3, $backoff->failed(upForMs: 0));
        self::assertTrue($backoff->exhausted());
    }

    public function testBackoffRestartsTheStreakAtExactlyTheStableThreshold(): void
    {
        $backoff = new ReconnectBackoff(limit: 3, stableAfterMs: 1_000);
        $backoff->failed(upForMs: 0);
        $backoff->failed(upForMs: 0);

        self::assertSame(1, $backoff->failed(upForMs: 1_000));
        self::assertFalse($backoff->exhausted());
    }

    public function testBackoffSucceededClearsTheStreak(): void
    {
        $backoff = new ReconnectBackoff(limit: 2, stableAfterMs: 1_000);
        $backoff->failed(upForMs: 0);
        $backoff->succeeded();

        self::assertSame(1, $backoff->failed(upForMs: 0));
        self::assertFalse($backoff->exhausted());
    }
}
