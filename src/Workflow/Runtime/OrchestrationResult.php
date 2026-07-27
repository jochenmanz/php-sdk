<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Result of orchestration execution.
 */
class OrchestrationResult
{
    public function __construct(
        /** @var array<int, array{type: string, taskId: int, ...}> */
        public readonly array $actions = [],
        public readonly mixed $customStatus = null,
    ) {}
}
