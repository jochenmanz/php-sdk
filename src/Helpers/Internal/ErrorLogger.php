<?php

declare(strict_types=1);

namespace Dapr\Helpers\Internal;

use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;

/**
 * Writes to PHP's error log, so that a failing callback or worker is visible before the application configures a
 * logger. Debug messages are left out.
 *
 * @internal
 */
final class ErrorLogger extends AbstractLogger
{
    #[\Override]
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        if ($level === LogLevel::DEBUG) {
            return;
        }

        $placeholders = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof Stringable) {
                $placeholders["{{$key}}"] = (string) $value;
            }
        }
        $exception = $context['exception'] ?? null;
        $origin = $exception instanceof Throwable
            ? sprintf(' [%s in %s:%d]', $exception::class, $exception->getFile(), $exception->getLine())
            : '';

        error_log('[dapr] ' . strtr((string) $message, $placeholders) . $origin);
    }
}
