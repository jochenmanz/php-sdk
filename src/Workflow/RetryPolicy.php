<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/** Immutable retry configuration. Numbers are seconds. */
final readonly class RetryPolicy
{
    /** @internal */
    public int $firstRetryInterval;
    /** @internal */
    public ?int $maxRetryInterval;
    /** @internal */
    public ?int $retryTimeout;

    /** @param ?\Closure(TaskFailedException): bool $handle Pure predicate, evaluated again during replay. */
    // @mago-expect lint:excessive-parameter-list — public policy options follow the workflow retry contract
    public function __construct(
        /** @internal */
        public int $maxAttempts,
        int|float|\DateInterval $firstRetryInterval,
        /** @internal */
        public float $backoffCoefficient = 1.0,
        int|float|\DateInterval|null $maxRetryInterval = null,
        int|float|\DateInterval|null $retryTimeout = null,
        /** @internal */
        public ?\Closure $handle = null,
    ) {
        if ($maxAttempts < 1 || !is_finite($backoffCoefficient) || $backoffCoefficient < 1) {
            throw new \InvalidArgumentException(
                'Attempts must be positive and the backoff coefficient finite and at least one.',
            );
        }
        $this->firstRetryInterval = self::milliseconds($firstRetryInterval);
        $this->maxRetryInterval = $maxRetryInterval === null ? null : self::milliseconds($maxRetryInterval);
        $this->retryTimeout = $retryTimeout === null ? null : self::milliseconds($retryTimeout);
    }

    /**
     * @internal
     *
     * Delay after failed attempt n (one-based), in whole milliseconds.
     */
    public function delay(int $attempt): int
    {
        if ($attempt < 1) {
            throw new \InvalidArgumentException('Attempt must be positive.');
        }
        $delay = $this->firstRetryInterval * ($this->backoffCoefficient ** ($attempt - 1));
        $limit = $this->maxRetryInterval ?? PHP_INT_MAX;

        return $delay >= $limit ? $limit : (int) $delay;
    }

    private static function milliseconds(int|float|\DateInterval $duration): int
    {
        if ($duration instanceof \DateInterval) {
            if ($duration->y !== 0 || $duration->m !== 0 || $duration->invert !== 0) {
                throw new \InvalidArgumentException('Intervals cannot contain years, months or be inverted.');
            }
            $duration =
                ((((($duration->d * 24) + $duration->h) * 60) + $duration->i) * 60) + $duration->s + $duration->f;
        }
        if (!is_finite((float) $duration) || $duration <= 0 || ($duration * 1000) >= PHP_INT_MAX) {
            throw new \InvalidArgumentException('Duration must be positive, finite and representable in milliseconds.');
        }

        return (int) ($duration * 1000);
    }
}
