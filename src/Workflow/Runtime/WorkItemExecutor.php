<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Does the work the sidecar hands out: one turn of a workflow, or one activity.
 *
 * @internal
 */
interface WorkItemExecutor
{
    /**
     * @param string $workItem the encoded `WorkItem` message
     *
     * @return WorkItemResult|null null for an item that needs no answer
     */
    public function execute(string $workItem): ?WorkItemResult;
}
