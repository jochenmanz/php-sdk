<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;

/**
 * Coordinates `SIGTERM` and `SIGINT` handling for all workflow workers in the process (when `ext-pcntl` is installed).
 * Because PHP maintains one handler per signal, active workers share this registry.
 *
 * @internal
 */
final class StopSignals
{
    /**
     * Deduplication window (ns): Ctrl-C signals the entire process group, and supervisors like `dapr run` forward it
     * once more.
     */
    private const int SAME_REQUEST = 1_000_000_000;

    /** @var array<int, WorkItemLoop> the running workers, by object ID */
    private static array $loops = [];

    /** @var array<int, callable|int> prior signal handlers while installed */
    private static array $previous = [];

    private static bool $wasAsync = false;

    private static ?Closure $handler = null;

    /** Monotonic timestamp (`hrtime()`) of the first stop signal. */
    private static ?int $stoppedAt = null;

    private function __construct() {}

    public static function watch(WorkItemLoop $loop): void
    {
        // Register before installing signal handlers so an immediate signal sees this loop.
        $isFirst = self::$loops === [];
        self::$loops[spl_object_id($loop)] = $loop;
        if (!$isFirst || !function_exists('pcntl_async_signals')) {
            return;
        }
        self::$stoppedAt = null;
        $ours = self::$handler ?? self::stop(...);
        self::$handler = $ours;
        $wasAsync = pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT] as $signal) {
            /** @var callable|int $handler */
            $handler = pcntl_signal_get_handler($signal);
            if ($handler === $ours) {
                continue; // Installed by an earlier worker along with its saved predecessor.
            }
            self::$previous[$signal] = $handler;
            self::$wasAsync = $wasAsync;
            pcntl_signal($signal, $ours);
        }
    }

    public static function unwatch(WorkItemLoop $loop): void
    {
        unset(self::$loops[spl_object_id($loop)]);
        if (self::$loops !== []) {
            return;
        }
        // Keep default handlers suppressed while shutting down so repeated signals within the grace window do not abort cleanup.
        $kept = self::$stoppedAt === null ? [] : self::defaults();
        foreach (array_diff_key(self::$previous, $kept) as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        if (self::$previous !== [] && $kept === []) {
            pcntl_async_signals(self::$wasAsync);
        }
        self::$previous = $kept;
    }

    /**
     * Restores PHP's default signal handlers once the grace window expires, so a subsequent signal can terminate a
     * worker blocked in a system call where user handlers never run.
     */
    public static function release(): void
    {
        if (!self::isNewRequest()) {
            return;
        }
        foreach (self::defaults() as $signal => $handler) {
            pcntl_signal($signal, $handler);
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

    /**
     * @return array<int, callable|int> prior handlers that were `SIG_DFL`
     */
    private static function defaults(): array
    {
        return array_filter(self::$previous, static fn(mixed $handler): bool => $handler === SIG_DFL);
    }

    private static function isNewRequest(): bool
    {
        return self::$stoppedAt !== null && ((int) hrtime(true) - self::$stoppedAt) > self::SAME_REQUEST;
    }
}
