<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\FailureDetails;

/**
 * The orchestrator could not run, or threw: the workflow fails.
 *
 * @internal
 */
final readonly class FailOrchestration implements OrchestrationAction
{
    public function __construct(
        public FailureDetails $failure,
    ) {}
}
