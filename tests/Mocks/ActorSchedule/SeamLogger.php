<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Psr\Log\AbstractLogger;
use Stringable;

final class SeamLogger extends AbstractLogger
{
    public function __construct(
        private readonly ActorWorld $world,
        private readonly Seams $seams,
    ) {}

    /**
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
