<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * A retry chain is waiting for attempt `$attempt`, scheduled at sequence ID `$taskId`.
 *
 * @internal
 */
final readonly class AttemptInFlight
{
    public function __construct(
        public int $attempt,
        public int $taskId,
    ) {}
}
