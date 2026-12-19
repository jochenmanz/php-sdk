<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
enum GroupCompletion
{
    case All;
    case First;
}
