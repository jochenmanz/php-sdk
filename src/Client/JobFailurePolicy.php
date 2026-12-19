<?php

declare(strict_types=1);

namespace Dapr\Client;

use JsonSerializable;

final readonly class JobFailurePolicy implements JsonSerializable
{
    /**
     * @param array<string, mixed> $policy
     */
    private function __construct(
        private array $policy,
    ) {}

    /** Use protobuf duration syntax (such as 0.5s); null $maxRetries retries indefinitely. */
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
