<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * What a task waits for. The values appear in failure messages.
 */
enum TaskKind: string
{
    case Activity = 'activity';
    case ChildWorkflow = 'childWorkflow';
    case IndependentWorkflow = 'independentWorkflow';
    case Timer = 'timer';
    case Event = 'event';
    case WhenAll = 'whenAll';
    case WhenAny = 'whenAny';
}
