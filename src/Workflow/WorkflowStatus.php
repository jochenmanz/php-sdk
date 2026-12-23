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

    /**
     * Dapr stopped the instance until its workers are replaced, usually because they lack its version or one of its
     * patches.
     */
    case STALLED = 'STALLED';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::COMPLETED, self::FAILED, self::TERMINATED, self::CANCELED => true,
            default => false,
        };
    }
}
