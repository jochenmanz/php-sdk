<?php

declare(strict_types=1);

namespace Dapr\Tracing\Internal;

/**
 * Notices when OpenTelemetry has no context for the current fiber. It only raises a warning then, and uses the context of the
 * main program, which may be about something else.
 *
 * @internal
 */
final class UnknownFiber
{
    public private(set) bool $isDetected = false;

    /** @var (callable(int, string, string, int): mixed)|null */
    private $previous;

    /**
     * Replaces the error handler of the app until {@see stop()}. Every other error still reaches it.
     */
    public function __construct()
    {
        $this->previous = set_error_handler($this->handle(...));
    }

    public function stop(): void
    {
        restore_error_handler();
    }

    private function handle(int $level, string $message, string $file, int $line): bool
    {
        if (str_contains($message, 'not initialized OpenTelemetry context')) {
            return $this->isDetected = true;
        }

        return $this->previous !== null && ($this->previous)($level, $message, $file, $line) !== false;
    }
}
