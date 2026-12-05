<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/** @internal */
enum GroupPhase
{
    case Running;
    /** A task failed; its siblings are cancelled and the failure is rethrown once every task has ended. */
    case Failed;
}
