<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Runtime\Action\OrchestrationAction;

/**
 * Result of orchestration execution.
 *
 * @internal
 */
class OrchestrationResult
{
    public function __construct(
        /** @var array<int, OrchestrationAction> By sequence ID, which is also the ID the sidecar gets for the action */
        public readonly array $actions = [],
        public readonly mixed $customStatus = null,
    ) {}
}
