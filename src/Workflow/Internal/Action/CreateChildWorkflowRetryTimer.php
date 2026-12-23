<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * The timer between two attempts of a child workflow.
 *
 * @internal
 */
final readonly class CreateChildWorkflowRetryTimer implements OrchestrationAction
{
    /**
     * @param string $instanceId The instance ID of the first attempt
     */
    public function __construct(
        public string $name,
        public \DateTimeImmutable $fireAt,
        public string $instanceId,
    ) {}
}
