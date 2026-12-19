<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/** @internal */
enum TaskPhase
{
    case NotStarted;
    case Running;
    case Suspended;
    case Finished;
}
