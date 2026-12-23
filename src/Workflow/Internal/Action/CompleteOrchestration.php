<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * The orchestrator returned: the workflow completes with its output.
 *
 * @internal
 */
final readonly class CompleteOrchestration implements OrchestrationAction
{
    public function __construct(
        public mixed $result,
    ) {}
}
