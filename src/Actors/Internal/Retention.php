<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * What happens to an activation when its last turn has left. It only rises: `Keep < Drop < Poison`.
 *
 * @internal
 */
enum Retention: int
{
    case Keep = 0;
    /** Commit, then forget the activation. */
    case Drop = 1;
    /** Do not commit, and fail: the states may have lost changes of the open turns, or have some of a failed one. */
    case Poison = 2;

    public function raise(self $other): self
    {
        return $other->value > $this->value ? $other : $this;
    }
}
