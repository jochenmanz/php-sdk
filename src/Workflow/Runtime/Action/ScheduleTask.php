<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

use Dapr\Workflow\Runtime\TargetApp;

/**
 * @internal
 */
final readonly class ScheduleTask implements OrchestrationAction
{
    public function __construct(
        public string $name,
        public mixed $input,
        public string $taskExecutionId,
        public ?TargetApp $target = null,
    ) {}
}
