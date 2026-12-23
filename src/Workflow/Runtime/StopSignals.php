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
    /** @var array<int, WorkItemLoop> the running workers, by object ID */
    private static array $loops = [];

    /** @var array<int, callable|int> what handled the signals before, while a worker runs */
    private static array $previous = [];

    private static bool $wasAsync = false;

    private function __construct() {}

    public static function watch(WorkItemLoop $loop): void
    {
        // Registered before the handlers, so that a signal in between finds it
        $isFirst = self::$loops === [];
        self::$loops[spl_object_id($loop)] = $loop;
        if ($isFirst && function_exists('pcntl_async_signals')) {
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
        foreach (self::$previous as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        self::$previous = [];
        pcntl_async_signals(self::$wasAsync);
    }

    /**
     * Only asks the workers to stop. The next signal ends the process, for an activity that takes too long.
     */
    private static function stop(): void
    {
        foreach (array_keys(self::$previous) as $signal) {
            pcntl_signal($signal, SIG_DFL);
        }
        foreach (self::$loops as $loop) {
            $loop->stop();
        }
    }
}
