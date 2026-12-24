<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Worker\JsonPayload;

/**
 * @internal
 */
final readonly class ScheduleTask implements OrchestrationAction
{
    public mixed $input;

    public function __construct(
        public string $name,
        mixed $input,
        public string $taskExecutionId,
        public ?string $appId = null,
        public ?HistoryPropagation $propagation = null,
    ) {
        // The workflow may change the object before the turn ends.
        $this->input = JsonPayload::snapshot($input);
    }
}
