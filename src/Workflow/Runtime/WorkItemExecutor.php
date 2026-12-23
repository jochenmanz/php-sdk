<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Exceptions\DaprException;

/**
 * Does the work the sidecar hands out: one turn of a workflow, or one activity.
 *
 * @internal
 */
interface WorkItemExecutor
{
    /**
     * @param string $workItem the encoded `WorkItem` message
     * @param Closure(): bool $isWanted false once the worker is stopping, so an executor that waits for something to
     *                                  recover gives up
     *
     * @return WorkItemResult|null null for an item that needs no answer
     *
     * @throws DaprException when the item could not be executed
     */
    public function execute(string $workItem, Closure $isWanted): ?WorkItemResult;
}
