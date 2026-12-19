<?php

declare(strict_types=1);

namespace Dapr\Workflow;

enum WorkflowStatus: string
{
    case RUNNING = 'RUNNING';
    case COMPLETED = 'COMPLETED';
    case CONTINUED_AS_NEW = 'CONTINUED_AS_NEW';
    case FAILED = 'FAILED';
    case CANCELED = 'CANCELED';
    case TERMINATED = 'TERMINATED';
    case PENDING = 'PENDING';
    case SUSPENDED = 'SUSPENDED';
    /** The instance's history needs a workflow version this app does not provide. */
    case STALLED = 'STALLED';

    /**
     * Whether the instance has finished and will not change again on its own.
     */
    public function isTerminal(): bool
    {
        return match ($this) {
            self::COMPLETED, self::FAILED, self::TERMINATED, self::CANCELED => true,
            default => false,
        };
    }
}
