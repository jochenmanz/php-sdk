<?php

declare(strict_types=1);

namespace Dapr\Client;

use JsonSerializable;

/**
 * What the scheduler does when the app fails to handle a triggered job: retry at a constant interval, or drop it.
 */
final readonly class JobFailurePolicy implements JsonSerializable
{
    /**
     * @param array<string, mixed> $policy the `failure_policy` body Dapr expects
     */
    private function __construct(
        private array $policy,
    ) {}

    /**
     * Retries every `$interval` (a Go duration such as `5s`), at most `$maxRetries` times (null retries forever).
     */
    public static function constant(string $interval, ?int $maxRetries = null): self
    {
        $constant = ['interval' => $interval];
        if ($maxRetries !== null) {
            $constant['maxRetries'] = $maxRetries;
        }

        return new self(['constant' => $constant]);
    }

    /**
     * Gives up on the first failure.
     */
    public static function drop(): self
    {
        return new self(['drop' => new \stdClass()]);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->policy;
    }
}
