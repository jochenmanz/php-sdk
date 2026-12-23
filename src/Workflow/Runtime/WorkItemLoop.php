<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Concurrency\Await;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Concurrency\Scheduler;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\GrpcException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Grpc\GrpcStatus;
use Dapr\Grpc\Internal\Channel;
use Psr\Log\LoggerInterface;

/**
 * Takes work items from the sidecar, has them executed and reports the results, on one gRPC connection.
 *
 * It alone reconnects: when the connection or a call on it fails, the whole session ends and a new one begins. The
 * sidecar hands out again what was not reported by then, so nothing is lost, and an activity may run twice.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods — the life of a session, and the two hooks of the scheduler
final class WorkItemLoop implements Ticker
{
    private const string HELLO = '/TaskHubSidecarService/Hello';
    private const string GET_WORK_ITEMS = '/TaskHubSidecarService/GetWorkItems';

    /** The worker accepts health pings, which keep proxies from closing a quiet stream. */
    private const int HEALTH_PING = 3;

    private const float HELLO_TIMEOUT = 10.0;

    private const int LONGEST_DELAY_MS = 30_000;

    /** Sessions that may fail in a row before the loop gives up. */
    private const int MAX_FAILURES = 5;

    /** How long a session must last for its failure to begin a new row. */
    private const int STABLE_AFTER_MS = 60_000;

    /** Failures that do not say whether the sidecar has the result. */
    private const array UNCERTAIN = [
        GrpcStatus::UNAVAILABLE,
        GrpcStatus::DEADLINE_EXCEEDED,
        GrpcStatus::CANCELLED,
        GrpcStatus::INTERNAL,
        GrpcStatus::UNKNOWN,
    ];

    private WorkerPhase $phase = WorkerPhase::Idle;

    private ?WorkItemQueue $queue = null;

    /**
     * @param Closure(): Channel $connect
     * @param positive-int $concurrency how many work items may be in progress at the same time
     * @param int $firstDelayMs the pause before a new connection, which doubles with each failure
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
     * Serves until {@see stop()}.
     *
     * @throws IllegalStateTransition when it is running already
     * @throws DaprException the last failure, when the sidecar refuses the credentials or stays unreachable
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
            // In a task, so that every wait keeps the scheduler going, which also notices a stop
            Concurrent::all(fn() => $this->serve(new ReconnectBackoff(self::MAX_FAILURES, self::STABLE_AFTER_MS)));
        } finally {
            StopSignals::unwatch($this);
            $this->phase = WorkerPhase::Idle;
        }
    }

    /**
     * Asks the loop to end after the work in progress. Only notes the request, so a signal handler may call it at any
     * point; the next scheduler round acts on it.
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
        if ($this->phase === WorkerPhase::Stopping) {
            $this->queue?->release();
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
            // In short steps, so a stop does not wait for the whole delay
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
            $channel->unary(self::HELLO, [], self::HELLO_TIMEOUT);
            $this->serveOver($channel);
        } finally {
            $this->queue = null;
            $channel->close();
        }
    }

    /**
     * Ends with the connection: results can only be reported on it, so work in progress is cancelled when it closes, and
     * the sidecar hands it out again.
     *
     * @throws DaprException when the connection or a call on it fails, but not when it closes in good order
     */
    private function serveOver(Channel $channel): void
    {
        try {
            $queue = new WorkItemQueue($channel->serverStream(self::GET_WORK_ITEMS, ['capabilities' => [
                self::HEALTH_PING,
            ]]));
            $this->queue = $queue;
            $this->logger->info('The workflow worker is connected');
            Concurrent::race(static fn(): null => Await::polled($channel->closing()), function () use (
                $channel,
                $queue,
            ): void {
                Concurrent::all(...array_fill(0, $this->concurrency, fn() => $this->work($channel, $queue)));
                if (!$channel->acceptsCalls()) {
                    Await::polled($channel->closing());
                }
            });
        } catch (DaprException $failure) {
            // A connection that closes in good order may refuse or break off the last calls
            if (!$channel->isDraining() || self::isRefusal($failure)) {
                throw $failure;
            }
        }
        if ($channel->isDraining()) {
            $this->logger->info('The sidecar closed the workflow connection in good order');
        }
    }

    /**
     * One item that cannot be executed must not disturb the others, so only the connection's failures end the session.
     *
     * @throws DaprException when the connection fails
     */
    private function work(Channel $channel, WorkItemQueue $queue): void
    {
        $isWanted = fn(): bool => $this->isRunning() && $channel->acceptsCalls();
        while ($isWanted() && ($item = $queue->next()) !== null) {
            try {
                $result = $this->executor->execute($item, $isWanted);
            } catch (DaprException $failure) {
                if ($isWanted()) {
                    $this->logger->error('A workflow item could not be executed: {message}', [
                        'message' => $failure->getMessage(),
                        'exception' => $failure,
                    ]);
                }
                continue;
            }
            if ($result !== null && $channel->acceptsCalls()) {
                $this->report($channel, $result);
            }
        }
    }

    /**
     * @throws DaprException when the result may not have arrived; in a new session the sidecar hands the item out again
     */
    private function report(Channel $channel, WorkItemResult $result): void
    {
        try {
            $channel->send($result->kind->rpc(), $result->message);
        } catch (GrpcException $refused) {
            if (in_array($refused->status, self::UNCERTAIN, true)) {
                throw $refused;
            }
            $this->logger->error('The sidecar refused the result of a workflow item: {message}', [
                'message' => $refused->getMessage(),
                'exception' => $refused,
            ]);
            // Without any answer the workflow would wait forever, and the same answer would be too large again
            if ($refused->status === GrpcStatus::RESOURCE_EXHAUSTED) {
                $failed = $result->refused("The result is too large for the sidecar: {$refused->getMessage()}");
                $channel->send($failed->kind->rpc(), $failed->message);
            }
        }
    }

    /**
     * Read through a method, because {@see stop()} may change the phase between any two statements.
     */
    private function isRunning(): bool
    {
        return $this->phase === WorkerPhase::Running;
    }

    /**
     * Whether trying again cannot help.
     */
    private static function isRefusal(DaprException $failure): bool
    {
        return $failure instanceof GrpcException
        && in_array(
            $failure->status,
            [GrpcStatus::UNAUTHENTICATED, GrpcStatus::PERMISSION_DENIED, GrpcStatus::UNIMPLEMENTED],
            true,
        );
    }

    private static function now(): int
    {
        return intdiv((int) hrtime(true), 1_000_000);
    }
}
