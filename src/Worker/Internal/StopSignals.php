<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

use Dapr\Concurrency\Concurrent;

/**
 * Coordinates `SIGTERM` and `SIGINT` handling for all workers in the process (when `ext-pcntl` is installed).
 * PHP keeps one handler per signal, so the workers share this one. The previous handlers return with the last worker.
 *
 * @internal
 */
final class StopSignals
{
    /**
     * Deduplication window (ns): Ctrl-C signals the entire process group, and supervisors like `dapr run` forward it
     * once more.
     */
    private const int SAME_REQUEST = 500_000_000;

    /** @var array<int, StreamWorker> workers that no signal has stopped yet, keyed by object ID */
    private static array $running = [];

    /** @var array<int, StreamWorker> workers finishing their work after a signal, keyed by object ID */
    private static array $draining = [];

    /** Monotonic timestamp (`hrtime()`) of the last stop request. */
    private static ?int $stoppedAt = null;

    private static ?int $pending = null;

    private static ?SignalHandlers $handlers = null;

    private function __construct() {}

    public static function watch(StreamWorker $loop): void
    {
        self::dispatch();
        // A worker that starts together with others may get here only after the signal that has stopped them.
        if (self::expectsRepeats()) {
            self::$draining[spl_object_id($loop)] = $loop;
            $loop->stop();

            return;
        }
        // Register before installing signal handlers so an immediate signal sees this loop.
        self::$running[spl_object_id($loop)] = $loop;
        self::$handlers ??= new SignalHandlers(static function (int $signal): void {
            self::$pending = $signal;
        });
        self::$handlers->install();
    }

    public static function unwatch(StreamWorker $loop): void
    {
        $id = spl_object_id($loop);
        unset(self::$running[$id], self::$draining[$id]);
        if (self::$running === [] && self::$draining === []) {
            self::$handlers?->restore();
            self::$stoppedAt = null;
            self::$pending = null;

            return;
        }
        // The worker that ended may have been the only one still running.
        self::release();
    }

    /**
     * After a stop signal, waits until its repetitions have arrived. With the previous handler back in place, one of
     * them could end the process with an error.
     */
    public static function awaitRepeats(): void
    {
        self::dispatch();
        while (self::expectsRepeats()) {
            Concurrent::delay(0.05);
        }
    }

    /**
     * Lets the next signal terminate the process, even in a system call, once all workers are draining and the window
     * has passed.
     */
    public static function release(): void
    {
        if (self::$running === [] && self::$draining !== [] && !self::expectsRepeats()) {
            self::$handlers?->release();
        }
    }

    /**
     * Requests graceful shutdown of the running workers. When all of them are draining already, a signal after the
     * window terminates the process immediately.
     */
    public static function dispatch(): void
    {
        $signal = self::$pending;
        if ($signal === null) {
            return;
        }
        self::$pending = null;
        if (self::expectsRepeats()) {
            return;
        }
        if (self::$running === []) {
            exit(128 + $signal);
        }
        self::$stoppedAt = (int) hrtime(true);
        $stopped = self::$running;
        self::$running = [];
        self::$draining += $stopped;
        foreach ($stopped as $loop) {
            $loop->stop();
        }
    }

    private static function expectsRepeats(): bool
    {
        return self::$stoppedAt !== null && ((int) hrtime(true) - self::$stoppedAt) <= self::SAME_REQUEST;
    }
}
