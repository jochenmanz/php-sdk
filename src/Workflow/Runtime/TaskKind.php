<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * What a task waits for. The values are the strings that history comparisons, failure messages and orchestrator code
 * (`$task->type`) have always used.
 *
 * @internal
 */
enum TaskKind: string
{
    case Activity = 'activity';
    case ChildWorkflow = 'childWorkflow';
    case Timer = 'timer';
    case Event = 'event';
    case WhenAll = 'whenAll';
    case WhenAny = 'whenAny';
}
