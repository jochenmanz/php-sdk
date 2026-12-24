<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Grpc\Internal\Channel;

/**
 * An executor that keeps the histories of the instances between their turns, so that the sidecar sends only new events.
 *
 * @internal
 */
interface RemembersHistory
{
    /**
     * The executor for one connection: the sidecar counts on what it has sent over the same connection before.
     */
    public function connectedTo(Channel $channel): WorkItemExecutor;
}
