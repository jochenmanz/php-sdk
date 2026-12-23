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
    case Keep = 0;

    // Vacate after settlement without evicting the cache, including after a surviving turn commits.
    case Drop = 1;

    // Evict the cache after settlement.
    case Clear = 2;

    /** A sibling turn unwound or exited during nested rollback; do not commit; roll back, clear or dirty the state, and fail. */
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
