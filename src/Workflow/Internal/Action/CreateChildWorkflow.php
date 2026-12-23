<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\HistoryPropagation;

/**
 * @internal
 */
final readonly class CreateChildWorkflow implements OrchestrationAction
{
    /**
     * @param ?string $retryParentInstanceId Retry attempts 2 and later: the instance ID of the first attempt
     */
    // @mago-expect lint:excessive-parameter-list — the fields of the protocol's action
    public function __construct(
        public string $instanceId,
        public string $name,
        public mixed $input,
        public ?string $retryParentInstanceId = null,
        public ?string $appId = null,
        public ?HistoryPropagation $propagation = null,
    ) {}
}
