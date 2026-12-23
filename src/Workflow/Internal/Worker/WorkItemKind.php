<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

/**
 * @internal
 */
enum WorkItemKind: string
{
    case Workflow = 'workflow';
    case Activity = 'activity';

    /**
     * The call that reports the result to the sidecar.
     */
    public function rpc(): string
    {
        return match ($this) {
            self::Workflow => '/TaskHubSidecarService/CompleteWorkflowTask',
            self::Activity => '/TaskHubSidecarService/CompleteActivityTask',
        };
    }

    /**
     * That call's request message.
     */
    public function message(): string
    {
        return match ($this) {
            self::Workflow => 'WorkflowResponse',
            self::Activity => 'ActivityResponse',
        };
    }
}
