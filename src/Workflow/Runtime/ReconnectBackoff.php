<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Counts how many times in a row the worker failed to keep a sidecar connection.
 *
 * A connection that stayed up for `$stableAfterMs` before it failed was healthy for a while, so its failure starts a
 * new streak instead of adding to the old one. Without that, a worker that outlives a handful of sidecar restarts
 * would die however long it served between them.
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
