<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * What the runner must do to cancel one task, decided by the task from its own phase.
 *
 * @internal
 */
enum CancelStep
{
    /** Finished already, running (it gets the exception at its next wait) or asked before: nothing to do. */
    case Nothing;
    /** The fiber never started: end the task without running it. */
    case DropUnstarted;
    /** Suspended on a call: abort the call, then throw into the fiber. */
    case AbortCall;
    /** Suspended on a nested group: cancel its tasks, and throw into the fiber only once they have all ended. */
    case UnwindDescendants;
}
