<?php

declare(strict_types=1);

namespace Dapr\Client\Transport;

/**
 * A {@see SidecarTransport} that says whether the scheduler polls its calls, so a task can suspend on them. A transport
 * that does not implement this, or answers false, has its calls waited on blockingly, which holds up every other task.
 */
interface PollableTransport extends SidecarTransport
{
    /** True when the calls of this transport make progress while the scheduler polls its tickers. */
    public function isPolled(): bool;
}
