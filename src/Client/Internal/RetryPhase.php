<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

/** @internal */
enum RetryPhase
{
    case Attempting;
    case Cancelled;
    case Settled;
}
