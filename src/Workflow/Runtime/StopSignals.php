<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Concurrency\Concurrent;

/**
 * Coordinates `SIGTERM` and `SIGINT` handling for all workflow workers in the process (when `ext-pcntl` is installed).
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

    /** @var array<int, WorkItemLoop> running workers, keyed by object ID */
    private static array $loops = [];

    /** @var array<int, callable|int> handlers replaced by ours, keyed by signal */
    private static array $previous = [];

    /** Async signal setting to restore; null while no worker runs. */
    private static ?bool $wasAsync = null;

    private static ?Closure $handler = null;

    /** Monotonic timestamp (`hrtime()`) of the first stop signal. */
    private static ?int $stoppedAt = null;

    private function __construct() {}

    public static function watch(WorkItemLoop $loop): void
    {
        // Register before installing signal handlers so an immediate signal sees this loop.
        self::$loops[spl_object_id($loop)] = $loop;
        // An earlier signal was not meant for this worker, which needs a graceful stop of its own.
        self::$stoppedAt = null;
        if (!function_exists('pcntl_async_signals')) {
            return;
        }
        $wasAsync = pcntl_async_signals(true);
        self::$wasAsync ??= $wasAsync;
        $ours = self::$handler ?? self::stop(...);
        self::$handler = $ours;
        foreach ([SIGTERM, SIGINT] as $signal) {
            /** @var callable|int $handler */
            $handler = pcntl_signal_get_handler($signal);
            // A signal the process ignores stays ignored, as for `php worker.php &` in a shell script.
            if (array_key_exists($signal, self::$previous) || $handler === SIG_IGN) {
                continue;
            }
            self::$previous[$signal] = $handler;
            pcntl_signal($signal, $ours);
        }
    }

    public static function unwatch(WorkItemLoop $loop): void
    {
        unset(self::$loops[spl_object_id($loop)]);
        if (self::$loops !== [] || self::$wasAsync === null) {
            return;
        }
        self::restore(self::$previous);
        pcntl_async_signals(self::$wasAsync);
        self::$wasAsync = null;
        self::$stoppedAt = null;
    }

    /**
     * After a stop signal, waits until its repetitions have arrived. With the default handler back in place, one of them
     * would end the process with an error.
     */
    public static function awaitRepeats(): void
    {
        while (self::$stoppedAt !== null && !self::isNewRequest()) {
            Concurrent::delay(0.05);
        }
    }

    /**
     * Restores PHP's default signal handlers once the window has passed, so a subsequent signal can terminate a worker
     * blocked in a system call, where user handlers never run.
     */
    public static function release(): void
    {
        if (self::isNewRequest()) {
            self::restore(array_filter(self::$previous, static fn(mixed $handler): bool => $handler === SIG_DFL));
        }
    }

    /**
     * Requests graceful shutdown on the first signal; terminates immediately on a follow-up signal after the window.
     */
    private static function stop(int $signal): void
    {
        if (self::isNewRequest()) {
            exit(128 + $signal);
        }
        self::$stoppedAt ??= (int) hrtime(true);
        foreach (self::$loops as $loop) {
            $loop->stop();
        }
    }

    private static function isNewRequest(): bool
    {
        return self::$stoppedAt !== null && ((int) hrtime(true) - self::$stoppedAt) > self::SAME_REQUEST;
    }

    /**
     * @param array<int, callable|int> $handlers
     */
    private static function restore(array $handlers): void
    {
        self::$previous = array_diff_key(self::$previous, $handlers);
        foreach ($handlers as $signal => $handler) {
            // The app may have installed a handler of its own in the meantime.
            if (pcntl_signal_get_handler($signal) !== self::$handler) {
                continue;
            }
            pcntl_signal($signal, $handler);
        }
    }
}
