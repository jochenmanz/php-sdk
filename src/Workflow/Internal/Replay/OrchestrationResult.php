<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\Internal\Action\OrchestrationAction;

/**
 * Result of orchestration execution.
 *
 * @internal
 */
final readonly class OrchestrationResult
{
    public function __construct(
        /** @var array<int, OrchestrationAction> By sequence ID, which is also the ID the sidecar gets for the action */
        public array $actions = [],
        public mixed $customStatus = null,
    ) {}
}
