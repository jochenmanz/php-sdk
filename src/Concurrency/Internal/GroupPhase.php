<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/** @internal */
enum GroupPhase
{
    case Running;
    case Failed;
    case Won;
}
