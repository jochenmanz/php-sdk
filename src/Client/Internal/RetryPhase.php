<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/** @internal */
enum RetryPhase
{
    /** An attempt is in flight, or backing off before it starts. */
    case Attempting;
    /** The caller cancelled: no further attempt starts. */
    case Cancelled;
    /** The call has its final answer. */
    case Settled;
}
