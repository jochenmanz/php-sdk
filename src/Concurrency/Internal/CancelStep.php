<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
enum CancelStep
{
    /** Already finished, currently running (cancelled at next wait), or previously requested: no action needed. */
    case Nothing;
    case DropUnstarted;
    case AbortCall;
    /** Suspended on a nested group: cancel descendants first and throw into this fiber only once they settle. */
    case UnwindDescendants;
}
