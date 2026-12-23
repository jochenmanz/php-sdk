<?php

declare(strict_types=1);

namespace Dapr\Client;

use JsonSerializable;

/**
 * What the scheduler does when the app fails to handle a job.
 */
final readonly class JobFailurePolicy implements JsonSerializable
{
    private function __construct(
        /** Whether a failed job is retried; `false` for {@see drop()}. */
        public bool $retries,
        /** Time between two attempts, such as `1.5s`; `null` for the scheduler's default. */
        public ?string $interval = null,
        /** `null` retries without limit. */
        public ?int $maxRetries = null,
    ) {}

    /**
     * Retries at a fixed interval.
     *
     * @param string $interval protobuf duration, such as `0.5s`
     * @param int|null $maxRetries `null` retries without limit
     */
    public static function constant(string $interval, ?int $maxRetries = null): self
    {
        return new self(true, $interval, $maxRetries);
    }

    /** Gives up after the first failure. */
    public static function drop(): self
    {
        return new self(false);
    }

    /**
     * @param array<array-key, mixed> $policy
     *
     * @internal reads the policy of a job that the sidecar returns
     */
    public static function fromArray(array $policy): ?self
    {
        if (!is_array($policy['constant'] ?? null)) {
            return array_key_exists('drop', $policy) ? self::drop() : null;
        }
        $constant = $policy['constant'];

        return new self(
            true,
            is_string($constant['interval'] ?? null) ? $constant['interval'] : null,
            is_int($constant['maxRetries'] ?? null) ? $constant['maxRetries'] : null,
        );
    }

    /**
     * @return array<string, object>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        if (!$this->retries) {
            return ['drop' => new \stdClass()];
        }
        $limits = ['interval' => $this->interval, 'maxRetries' => $this->maxRetries];

        return ['constant' => (object) array_filter($limits, static fn(mixed $limit): bool => $limit !== null)];
    }
}
