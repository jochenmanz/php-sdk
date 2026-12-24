<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * What happens to an activation when its outermost turn returns. It only rises: `Keep < Drop < Poison`.
 *
 * @internal
 */
enum Retention: int
{
    case Keep = 0;
    /** Commit, then forget the activation. */
    case Drop = 1;
    /** Do not commit, and fail: a sibling turn unwound, or left during the rollback of a nested one. */
    case Poison = 2;

    public function raise(self $other): self
    {
        return $other->value > $this->value ? $other : $this;
    }
}
