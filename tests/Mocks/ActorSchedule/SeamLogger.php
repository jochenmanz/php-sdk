<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * {@see \Psr\Log\LoggerInterface} seam double that records entries in {@see ActorWorld}
 * and exposes a suspension/fault seam at {@see Seams::LOGGER_LOG}.
 */
final class SeamLogger extends AbstractLogger
{
    public function __construct(
        private readonly ActorWorld $world,
        private readonly Seams $seams,
    ) {}

    /**
     * @param mixed               $level
     * @param string|Stringable   $message
     * @param array<string,mixed> $context
     */
    #[\Override]
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $levelStr = is_string($level) ? $level : (string) $level;
        $messageStr = (string) $message;

        $this->world->recordLog($levelStr, $messageStr, $context, ScheduleSession::currentFiberName());
        $this->seams->point(Seams::LOGGER_LOG, [
            'level' => $levelStr,
            'message' => $messageStr,
            'context' => $context,
        ]);
    }
}
