<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * Monotone retention lattice for an active actor generation. Retention only rises within a generation:
 * `Keep < Drop < Clear < Poison`.
 *
 * @internal
 */
enum Retention: int
{
    /** Retain activation in `Active(turns: 0)` after outermost commit succeeds. */
    case Keep = 0;

    /** Vacate slot after outermost settlement (commit of a surviving outer turn's post-rollback writes, or rollback when the outermost turn failed) without requesting cache eviction. */
    case Drop = 1;

    /** Clear actor cache (`Clearing`) after outermost commit or rollback. */
    case Clear = 2;

    /** A sibling turn unwound or exited during nested rollback; never commit, roll back, clear/dirty, and fail. */
    case Poison = 3;

    public function raise(self $other): self
    {
        return $other->value > $this->value ? $other : $this;
    }

    public function atLeast(self $minimum): bool
    {
        return $this->value >= $minimum->value;
    }
}
