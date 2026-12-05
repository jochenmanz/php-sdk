<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/** @internal */
enum TaskPhase
{
    /** The fiber exists but has not run. */
    case NotStarted;
    /** The fiber is executing, or has been resumed and has not yet suspended again. */
    case Running;
    /** The fiber waits on a promise or on a nested group. */
    case Suspended;
    /** The fiber returned, threw, or was cancelled before it started. */
    case Finished;
}
