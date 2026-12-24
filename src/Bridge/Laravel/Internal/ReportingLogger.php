<?php

declare(strict_types=1);

namespace Dapr\Bridge\Laravel\Internal;

use Closure;
use Dapr\Exceptions\TaskCancelled;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;

/**
 * Hands the exceptions of handlers, actors and workflows to the exception handler of the app, as Laravel does with those of
 * controllers and queued jobs. Error trackers and the app's own `report()` callbacks learn of them only there, because the SDK
 * answers the sidecar itself instead of letting the exception through.
 *
 * @internal
 */
final class ReportingLogger extends AbstractLogger
{
    /**
     * @param ?Closure(): ExceptionHandler $exceptions asked each time, because a test may replace the handler; null in a
     *                                                 container without one
     */
    public function __construct(
        private readonly LoggerInterface $log,
        private readonly ?Closure $exceptions,
    ) {}

    /**
     * @param string|Stringable $message untyped, because psr/log 1 declares it so
     * @param array<array-key, mixed> $context
     */
    #[\Override]
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        // @mago-expect analysis:mixed-assignment — a log context takes any value
        $failure = $context['exception'] ?? null;
        if (
            $this->exceptions === null
            || !$failure instanceof Throwable
            || !in_array($level, [LogLevel::ERROR, LogLevel::CRITICAL], true)
        ) {
            $this->log->log($level, $message, $context);

            return;
        }
        // Tells which event or activity it was. The handler of the app logs the exception itself.
        $this->log->log($level, $message, array_diff_key($context, ['exception' => true]));
        try {
            ($this->exceptions)()->report($failure);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $unreported) {
            // It must not change what the sidecar is told, or end a worker.
            $this->log->error('An exception could not be reported: {message}', [
                'message' => $unreported->getMessage(),
                'exception' => $failure,
            ]);
        }
    }
}
