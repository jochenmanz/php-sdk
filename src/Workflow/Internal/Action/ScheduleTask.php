<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\HistoryPropagation;

/**
 * @internal
 */
final readonly class ScheduleTask implements OrchestrationAction
{
    public function __construct(
        public string $name,
        public mixed $input,
        public string $taskExecutionId,
        public ?string $appId = null,
        public ?HistoryPropagation $propagation = null,
    ) {}
}
