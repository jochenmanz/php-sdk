<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;

/**
 * Installs one handler for the stop signals of a process and puts everything back afterwards. Handlers the app installs
 * in the meantime and ignored signals are left alone. Without `ext-pcntl` it does nothing.
 *
 * @internal
 */
final class SignalHandlers
{
    /** @var array<int, callable|int> handlers to restore, keyed by signal */
    private array $previous = [];

    /** @var array<int, true> signals switched to the default handler until the next {@see install()} */
    private array $released = [];

    /** Async signal setting to restore; null while nothing is installed. */
    private ?bool $wasAsync = null;

    /**
     * @param Closure(int): void $handler
     */
    public function __construct(
        private readonly Closure $handler,
    ) {}

    public function install(): void
    {
        if (!function_exists('pcntl_async_signals')) {
            return;
        }
        $wasAsync = pcntl_async_signals(true);
        $this->wasAsync ??= $wasAsync;
        foreach ([SIGTERM, SIGINT] as $signal) {
            $current = self::current($signal);
            // A signal the process ignores stays ignored, as for `php worker.php &` in a shell script.
            if ($current === SIG_IGN || $current === $this->handler) {
                continue;
            }
            if ($current !== SIG_DFL || !array_key_exists($signal, $this->released)) {
                $this->previous[$signal] = $current;
            }
            unset($this->released[$signal]);
            pcntl_signal($signal, $this->handler);
        }
    }

    /**
     * Switches to PHP's default handlers, which also end a process that is blocked in a system call, where user
     * handlers never run.
     */
    public function release(): void
    {
        foreach (array_keys(array_diff_key($this->previous, $this->released)) as $signal) {
            // A library may have wrapped the handler for a moment; the next call tries again.
            if (!self::replace($signal, $this->handler, SIG_DFL)) {
                continue;
            }
            $this->released[$signal] = true;
        }
    }

    public function restore(): void
    {
        if ($this->wasAsync === null) {
            return;
        }
        foreach ($this->previous as $signal => $handler) {
            self::replace($signal, array_key_exists($signal, $this->released) ? SIG_DFL : $this->handler, $handler);
        }
        pcntl_async_signals($this->wasAsync);
        [$this->previous, $this->released, $this->wasAsync] = [[], [], null];
    }

    private static function replace(int $signal, callable|int $expected, callable|int $handler): bool
    {
        return self::current($signal) === $expected && pcntl_signal($signal, $handler);
    }

    private static function current(int $signal): callable|int
    {
        // @mago-expect lint:inline-variable-return — the variable carries the type that the analyzer's stubs get wrong
        /** @var callable|int $handler */
        $handler = pcntl_signal_get_handler($signal);

        return $handler;
    }
}
