<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

/**
 * The orchestrator returned: the workflow completes with its output.
 */
final readonly class CompleteOrchestration implements OrchestrationAction
{
    public function __construct(
        public mixed $result,
    ) {}
}
