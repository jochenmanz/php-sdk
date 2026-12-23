<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

use Dapr\Workflow\Runtime\TargetApp;

/**
 * Starts a workflow that does not report back to this one.
 *
 * @internal
 */
final readonly class StartIndependentWorkflow implements OrchestrationAction
{
    public function __construct(
        public string $instanceId,
        public string $name,
        public mixed $input,
        public ?\DateTimeImmutable $startAt = null,
        public ?TargetApp $target = null,
    ) {}
}
