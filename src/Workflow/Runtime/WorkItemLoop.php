<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Psr\Log\LoggerInterface;

/**
 * Receives work items from the sidecar, dispatches them to an executor, and reports results over one gRPC connection.
 *
 * Sole owner of reconnection: if the connection or any RPC fails, the entire session terminates and a new one opens.
 * Unreported work items are redelivered by the sidecar, so activities are at-least-once.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods — manages session lifecycle alongside scheduler ticker hooks
final class WorkItemLoop implements Ticker
{
    private const string HELLO = '/TaskHubSidecarService/Hello';
    private const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** Enable health pings so intermediaries do not drop an idle work-item stream. */
    private const int HEALTH_PING = 3;

    private const float HELLO_TIMEOUT = 10.0;

    private const int LONGEST_DELAY_MS = 30_000;

    /** Maximum consecutive session failures before exiting. */
    private const int MAX_FAILURES = 5;

    /** Minimum session uptime (ms) before resetting the consecutive failure streak. */
    private const int STABLE_AFTER_MS = 60_000;

    private WorkerPhase $phase = WorkerPhase::Idle;

    private ?WorkItemQueue $queue = null;

    /**
     * @param Closure(): Channel $connect
     * @param positive-int $concurrency max concurrent work items
     * @param int $firstDelayMs initial reconnect backoff in ms (doubles on each failure)
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly WorkItemExecutor $executor,
        private readonly int $concurrency,
        private readonly LoggerInterface $logger,
        private readonly int $firstDelayMs = 1_000,
    ) {
        Scheduler::get()->attach($this);
    }

    /**
     * Runs until {@see stop()} is called.
     *
     * @throws IllegalStateTransition if already running
     * @throws DaprException the last failure when credentials are rejected or the sidecar stays unreachable
     */
    public function run(): void
    {
        if ($this->phase === WorkerPhase::StopPending) {
            $this->phase = WorkerPhase::Idle;

            return;
        }
        if ($this->phase !== WorkerPhase::Idle) {
            throw IllegalStateTransition::of($this, $this->phase, 'run');
        }
        $this->phase = WorkerPhase::Running;
        StopSignals::watch($this);
        try {
            // Run inside a task so waits keep pumping the scheduler and observe stop requests.
            Concurrent::all(function (): void {
                try {
                    $this->serve(new ReconnectBackoff(self::MAX_FAILURES, self::STABLE_AFTER_MS));
                } finally {
                    StopSignals::awaitRepeats();
                }
            });
        } finally {
            StopSignals::unwatch($this);
            $this->phase = WorkerPhase::Idle;
        }
    }

    /**
     * Requests a graceful drain after in-flight work completes. Safe to call from a signal handler; the next
     * scheduler tick acts on it.
     */
    public function stop(): void
    {
        $this->phase = match ($this->phase) {
            WorkerPhase::Idle, WorkerPhase::StopPending => WorkerPhase::StopPending,
            WorkerPhase::Running, WorkerPhase::Stopping => WorkerPhase::Stopping,
        };
    }

    #[\Override]
    public function tick(): void
    {
        StopSignals::dispatch();
        if ($this->phase === WorkerPhase::Stopping) {
            $this->queue?->release();
            StopSignals::release();
        }
    }

    #[\Override]
    public function inFlight(): int
    {
        return 0;
    }

    private function serve(ReconnectBackoff $backoff): void
    {
        while ($this->isRunning()) {
            $began = self::now();
            try {
                $this->session();
                $backoff->succeeded();
                $delay = $this->firstDelayMs;
            } catch (DaprException $failure) {
                $attempt = $backoff->failed(self::now() - $began);
                if (self::isRefusal($failure) || $backoff->exhausted()) {
                    throw $failure;
                }
                $this->logger->warning('The workflow connection to the sidecar failed ({attempt}): {message}', [
                    'attempt' => $attempt,
                    'message' => $failure->getMessage(),
                    'exception' => $failure,
                ]);
                $delay = min($this->firstDelayMs * (2 ** ($attempt - 1)), self::LONGEST_DELAY_MS);
            }
            // Sleep in short slices so a stop request does not wait out the entire backoff.
            for ($until = self::now() + $delay; $this->isRunning() && self::now() < $until;) {
                Concurrent::delay(min(0.1, $delay / 1000));
            }
        }
    }

    /**
     * @throws DaprException when the connection or a call on it fails
     */
    private function session(): void
    {
        $channel = ($this->connect)();
        try {
            // GetWorkItems stays open while completions use the same connection.
            $channel->requireConcurrentStreams(2);
            $channel->unary(self::HELLO, [], self::HELLO_TIMEOUT);
            $this->serveOver($channel);
        } finally {
            $this->queue = null;
            $channel->close();
        }
    }

    /**
     * Ends when either the connection or work-item stream closes: the sidecar stops accepting results for that
     * session, so in-flight work is cancelled and redelivered by the sidecar.
     *
     * @throws DaprException on connection or RPC failure (suppressed during graceful drain)
     */
    private function serveOver(Channel $channel): void
    {
        try {
            $queue = new WorkItemQueue($channel, $channel->serverStream(self::GET_WORK_ITEMS, ['capabilities' => [
                self::HEALTH_PING,
            ]]));
            $this->queue = $queue;
            $this->logger->info('The workflow worker is connected');
            Concurrent::race($queue->awaitEnd(...), function () use ($channel, $queue): void {
                Concurrent::all(...array_fill(0, $this->concurrency, fn() => $this->work($channel, $queue)));
                if (!$queue->isOpen()) {
                    $queue->awaitEnd();
                }
            });
        } catch (DaprException $failure) {
            // A gracefully draining connection may reject or abort trailing calls.
            if (!$channel->isDraining() || self::isRefusal($failure)) {
                throw $failure;
            }
        }
        if ($channel->isDraining()) {
            $this->logger->info('Sidecar closed the workflow connection gracefully');
        }
    }

    /**
     * Isolates per-item execution failures so only transport errors terminate the session.
     *
     * @throws DaprException on connection failure
     */
    private function work(Channel $channel, WorkItemQueue $queue): void
    {
        $isWanted = fn(): bool => $this->isRunning() && $queue->isOpen();
        while (($item = $queue->next($isWanted)) !== null) {
            try {
                $result = $this->executor->execute($item, $isWanted);
            } catch (DaprException $failure) {
                if ($failure instanceof DispatchFailure) {
                    throw $failure;
                }
                if ($isWanted()) {
                    $this->logger->error('A workflow item could not be executed: {message}', [
                        'message' => $failure->getMessage(),
                        'exception' => $failure,
                    ]);
                }
                continue;
            }
            if ($result !== null && $queue->isOpen()) {
                $this->report($channel, $result);
            }
        }
    }

    /**
     * @throws DaprException when delivery of the result is uncertain (the sidecar will redeliver in a new session)
     */
    private function report(Channel $channel, WorkItemResult $result): void
    {
        try {
            $channel->send($result->kind->rpc(), $result->message);
        } catch (GrpcException $refused) {
            $failed = $result->refused($refused);
            $this->logger->error('The sidecar refused the result of a workflow item: {message}', [
                'message' => $refused->getMessage(),
                'exception' => $refused,
            ]);
            // Report a failure so the workflow does not hang forever retrying an oversized result.
            if ($failed !== null) {
                $channel->send($failed->kind->rpc(), $failed->message);
            }
        }
    }

    /**
     * Read via method because {@see stop()} may transition `$phase` between statements.
     */
    private function isRunning(): bool
    {
        StopSignals::dispatch();
        return $this->phase === WorkerPhase::Running;
    }

    /**
     * Returns whether retrying cannot resolve the error.
     */
    private static function isRefusal(DaprException $failure): bool
    {
        return (
            $failure instanceof InsufficientStreamCapacity
            || $failure instanceof DispatchFailure
            && $failure->permanent
            || $failure instanceof GrpcException
            && in_array(
                $failure->status,
                [GrpcStatus::UNAUTHENTICATED, GrpcStatus::PERMISSION_DENIED, GrpcStatus::UNIMPLEMENTED],
                true,
            )
        );
    }

    private static function now(): int
    {
        return intdiv((int) hrtime(true), 1_000_000);
    }
}
