<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\Internal\Worker\JsonPayload;

/**
 * Starts a workflow that does not report back to this one.
 *
 * @internal
 */
final readonly class StartIndependentWorkflow implements OrchestrationAction
{
    public mixed $input;

    public function __construct(
        public string $instanceId,
        public string $name,
        mixed $input,
        public ?\DateTimeImmutable $startAt = null,
        public ?string $appId = null,
    ) {
        // The workflow may change the object before the turn ends.
        $this->input = JsonPayload::snapshot($input);
    }
}
