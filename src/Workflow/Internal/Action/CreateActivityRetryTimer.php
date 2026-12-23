<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * The timer between two attempts of an activity.
 *
 * @internal
 */
final readonly class CreateActivityRetryTimer implements OrchestrationAction
{
    public function __construct(
        public string $name,
        public \DateTimeImmutable $fireAt,
        public string $taskExecutionId,
    ) {}
}
