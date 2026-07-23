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
}
