<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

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

    /** @var array<int, callable|int> what handled the signals before, while a worker runs */
    private static array $previous = [];

    private static bool $wasAsync = false;

    /** When the first signal came, in nanoseconds of `hrtime()`. */
    private static ?int $stoppedAt = null;

    private function __construct() {}

    public static function watch(WorkItemLoop $loop): void
    {
        // Registered before the handlers, so that a signal in between finds it
        $isFirst = self::$loops === [];
        self::$loops[spl_object_id($loop)] = $loop;
        if ($isFirst && function_exists('pcntl_async_signals')) {
            self::$stoppedAt = null;
            self::$wasAsync = pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                /** @var callable|int $handler */
                $handler = pcntl_signal_get_handler($signal);
                self::$previous[$signal] = $handler;
                pcntl_signal($signal, self::stop(...));
            }
        }
    }

    public static function unwatch(WorkItemLoop $loop): void
    {
        unset(self::$loops[spl_object_id($loop)]);
        if (self::$loops !== [] || self::$previous === []) {
            return;
        }
        // After a signal the process is about to end, and the default handler would let a repeated one break that off
        $isEnding = self::$stoppedAt !== null && in_array(SIG_DFL, self::$previous, true);
        foreach (self::$previous as $signal => $handler) {
            if ($isEnding && $handler === SIG_DFL) {
                continue;
            }
            pcntl_signal($signal, $handler);
        }
        self::$previous = [];
        pcntl_async_signals($isEnding || self::$wasAsync);
    }

    /**
     * Only asks the workers to stop. A later signal ends the process, for an activity that takes too long.
     */
    private static function stop(int $signal): void
    {
        $now = (int) hrtime(true);
        self::$stoppedAt ??= $now;
        if (($now - self::$stoppedAt) > self::SAME_REQUEST) {
            exit(128 + $signal);
        }
        foreach (self::$loops as $loop) {
            $loop->stop();
        }
    }
}
