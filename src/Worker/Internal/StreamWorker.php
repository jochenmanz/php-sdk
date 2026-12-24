<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Closure;
use Dapr\Concurrency\Concurrent;
use Dapr\Concurrency\Internal\Scheduler;
use Dapr\Concurrency\Internal\Ticker;
use Dapr\Exceptions\DaprException;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Exceptions\SidecarUnavailable;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Grpc\Internal\InsufficientStreamCapacity;
use Psr\Log\LoggerInterface;

/**
 * Runs a {@see StreamSession} for as long as the worker lives.
 *
 * Sole owner of reconnection: if the connection or any RPC fails, the entire session terminates and a new one opens. The
 * sidecar redelivers what the old session did not confirm.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — manages the worker lifecycle alongside scheduler ticker hooks
final class StreamWorker implements Ticker
{
    private const int LONGEST_DELAY_MS = 30_000;

    /** Maximum consecutive session failures before exiting. */
    private const int MAX_FAILURES = 5;

    /** Minimum session uptime (ms) before resetting the consecutive failure streak. */
    private const int STABLE_AFTER_MS = 60_000;

    private WorkerPhase $phase = WorkerPhase::Idle;

    /** When one of them is reached, the worker stops by itself. */
    public ?WorkerLimits $limits = null;

    /** When {@see run()} began, in milliseconds. */
    private int $startedAt = 0;

    /**
     * @param string $name what the worker serves, for log messages (e.g., `workflow`)
     * @param Closure(): Channel $connect
     * @param int $firstDelayMs initial reconnect backoff in ms (doubles on each failure)
     */
    public function __construct(
        private readonly string $name,
        private readonly Closure $connect,
        private readonly StreamSession $session,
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
        $this->startedAt = self::now();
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
        if (!$this->isRunning() && $this->phase === WorkerPhase::Stopping) {
            $this->session->release();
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
                $this->connect();
                $backoff->succeeded();
                $delay = $this->firstDelayMs;
            } catch (DaprException $failure) {
                $attempt = $backoff->failed(self::now() - $began);
                if ($this->isRefusal($failure) || $backoff->exhausted()) {
                    throw $failure;
                }
                $this->logger->warning("The {$this->name} connection to the sidecar failed ({attempt}): {message}", [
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
     * @throws DaprException on connection or RPC failure (suppressed during graceful drain)
     */
    private function connect(): void
    {
        $channel = ($this->connect)();
        try {
            $this->session->serve($channel, $this->isRunning(...));
            if ($this->isRunning() && !$channel->hasAnswered()) {
                throw new SidecarUnavailable('The sidecar closed the connection before it had served anything');
            }
        } catch (DaprException $failure) {
            // A gracefully draining connection may reject or abort trailing calls. One that drains before it has served
            // anything is a failure, or the worker would reconnect forever.
            if (!$channel->hasDrained() || !$channel->hasAnswered() || $this->isRefusal($failure)) {
                throw $failure;
            }
        } finally {
            $hasDrained = $channel->hasDrained();
            $channel->close();
        }
        if ($hasDrained) {
            $this->logger->info("Sidecar closed the {$this->name} connection gracefully");
        }
    }

    /**
     * Read via method because {@see stop()} may transition `$phase` between statements. Asked before each piece of work, because
     * there may be no tick while several of them are waiting.
     */
    private function isRunning(): bool
    {
        StopSignals::dispatch();
        $limit = $this->phase === WorkerPhase::Running
            ? $this->limits?->reachedAfter((self::now() - $this->startedAt) / 1000)
            : null;
        if ($limit !== null) {
            $this->logger->info("The {$this->name} worker stops, because it has reached its {$limit}");
            $this->stop();
        }

        return $this->phase === WorkerPhase::Running;
    }

    /**
     * Returns whether retrying cannot resolve the error.
     */
    private function isRefusal(DaprException $failure): bool
    {
        $refusals = [GrpcStatus::UNAUTHENTICATED, GrpcStatus::PERMISSION_DENIED, GrpcStatus::UNIMPLEMENTED];

        return (
            $failure instanceof InsufficientStreamCapacity
            || $failure instanceof GrpcException
            && in_array($failure->status, $refusals, true)
            || $this->session->isPermanent($failure)
        );
    }

    private static function now(): int
    {
        return intdiv((int) hrtime(true), 1_000_000);
    }
}
