<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Worker\JsonPayload;

/**
 * @internal
 */
final readonly class CreateChildWorkflow implements OrchestrationAction
{
    public mixed $input;

    /**
     * @param ?string $retryParentInstanceId Retry attempts 2 and later: the instance ID of the first attempt
     */
    // @mago-expect lint:excessive-parameter-list — the fields of the protocol's action
    public function __construct(
        public string $instanceId,
        public string $name,
        mixed $input,
        public ?string $retryParentInstanceId = null,
        public ?string $appId = null,
        public ?HistoryPropagation $propagation = null,
    ) {
        // The workflow may change the object before the turn ends.
        $this->input = JsonPayload::snapshot($input);
    }
}
