<?php

declare(strict_types=1);

namespace Dapr\Client;

use JsonSerializable;

final readonly class JobFailurePolicy implements JsonSerializable
{
    /**
     * @param array<string, mixed> $policy the `failure_policy` body Dapr expects
     */
    private function __construct(
        private array $policy,
    ) {}

    public static function constant(string $interval, ?int $maxRetries = null): self
    {
        $constant = ['interval' => $interval];
        if ($maxRetries !== null) {
            $constant['maxRetries'] = $maxRetries;
        }

        return new self(['constant' => $constant]);
    }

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
