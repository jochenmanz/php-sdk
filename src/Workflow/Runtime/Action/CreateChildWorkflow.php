<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

use Dapr\Workflow\Runtime\TargetApp;

/**
 * @internal
 */
final readonly class CreateChildWorkflow implements OrchestrationAction
{
    /**
     * @param ?string $retryParentInstanceId Retry attempts 2 and later: the instance ID of the first attempt
     */
    public function __construct(
        public string $instanceId,
        public string $name,
        public mixed $input,
        public ?string $retryParentInstanceId = null,
        public ?TargetApp $target = null,
    ) {}
}
