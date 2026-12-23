<?php

declare(strict_types=1);

namespace Dapr\Worker\Internal;

/**
 * Tracks consecutive connection failures of a worker.
 *
 * A connection that stayed healthy for at least `$stableAfterMs` resets the streak, preventing long-lived workers from
 * exiting after accumulating occasional sidecar restarts over time.
 *
 * @internal
 */
final class ReconnectBackoff
{
    private int $streak = 0;

    public function __construct(
        private readonly int $limit,
        private readonly int $stableAfterMs,
    ) {}

    /**
     * The connection ended normally.
     */
    public function succeeded(): void
    {
        $this->streak = 0;
    }

    /**
     * @return int This failure's one-based number in the current streak
     */
    public function failed(int $upForMs): int
    {
        if ($upForMs >= $this->stableAfterMs) {
            $this->streak = 0;
        }

        return ++$this->streak;
    }

    public function exhausted(): bool
    {
        return $this->streak >= $this->limit;
    }
}
