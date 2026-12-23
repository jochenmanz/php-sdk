<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * A retry chain is waiting for the timer at sequence ID `$timerTaskId`, which was armed after attempt `$attempt`
 * (scheduled at `$attemptTaskId`) failed.
 *
 * @internal
 */
final readonly class RetryTimerInFlight
{
    public function __construct(
        public int $attempt,
        public int $attemptTaskId,
        public int $timerTaskId,
    ) {}
}
