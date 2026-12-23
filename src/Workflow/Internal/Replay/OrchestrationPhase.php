<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

/**
 * Where an orchestration stands in the lifecycle history records. `Terminated` absorbs every later lifecycle event.
 *
 * @internal
 */
enum OrchestrationPhase
{
    case Active;
    case Suspended;
    case Terminated;
}
