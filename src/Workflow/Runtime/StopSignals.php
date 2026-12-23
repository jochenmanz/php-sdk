<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;

/**
 * Stops the workers of this process on `SIGTERM` or `SIGINT`, where `ext-pcntl` is installed. A process has one handler
 * per signal, so all of its workers share this one.
 *
 * @internal
 */
final class StopSignals
{
    /**
     * Nanoseconds in which further signals are the same request: Ctrl-C reaches the whole process group, and a parent
     * such as `dapr run` passes it on once more.
     */
    private const int SAME_REQUEST = 1_000_000_000;

    /** @var array<int, WorkItemLoop> the running workers, by object ID */
    private static array $loops = [];

    /** @var array<int, callable|int> what handled the signals before, as long as we do */
    private static array $previous = [];

    private static bool $wasAsync = false;

    private static ?Closure $handler = null;

    /** When the first signal came, in nanoseconds of `hrtime()`. */
    private static ?int $stoppedAt = null;

    private function __construct() {}

    public static function watch(WorkItemLoop $loop): void
    {
        // Registered before the handlers, so that a signal in between finds it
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
                continue; // left by an earlier worker, together with what it replaced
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
        // After a signal the process is about to end, and the default handler would let a repeated one break that off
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
     * Gives the signals back to PHP once a further one is a new request, so that it also ends a process that hangs in a
     * system call, where no handler runs.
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
     * Only asks the workers to stop. A later signal ends the process, for an activity that takes too long.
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
     * @return array<int, callable|int> those of the previous handlers that are PHP's own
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
