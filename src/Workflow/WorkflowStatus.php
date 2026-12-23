<?php

declare(strict_types=1);

namespace Dapr\Workflow;

enum WorkflowStatus: string
{
    case Running = 'RUNNING';
    case Completed = 'COMPLETED';
    case ContinuedAsNew = 'CONTINUED_AS_NEW';
    case Failed = 'FAILED';
    case Canceled = 'CANCELED';
    case Terminated = 'TERMINATED';
    case Pending = 'PENDING';
    case Suspended = 'SUSPENDED';

    /**
     * Dapr stopped the instance until its workers are replaced, usually because they lack its version or one of its
     * patches.
     */
    case Stalled = 'STALLED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Completed, self::Failed, self::Terminated, self::Canceled => true,
            default => false,
        };
    }
}
