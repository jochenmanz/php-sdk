<?php

declare(strict_types=1);

namespace Dapr\Configuration\Internal;

/**
 * When the store is compared with the applied values next, on one connection: not before the sidecar has confirmed the
 * subscription, then once after a short pause, and from then on at a fixed interval.
 *
 * @internal
 */
final class ComparisonTimer
{
    /** Null while the subscription is not confirmed. */
    private ?float $dueAt = null;

    /**
     * @param float $settling seconds from the confirmation to the first comparison
     * @param float $interval seconds between two comparisons
     */
    public function __construct(
        private readonly float $settling,
        private readonly float $interval,
    ) {}

    public function isRunning(): bool
    {
        return $this->dueAt !== null;
    }

    /** The subscription is confirmed. */
    public function start(): void
    {
        $this->dueAt = self::now() + min($this->settling, $this->interval);
    }

    public function isDue(): bool
    {
        return $this->dueAt !== null && self::now() >= $this->dueAt;
    }

    /** A comparison begins. */
    public function restart(): void
    {
        $this->dueAt = self::now() + $this->interval;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
