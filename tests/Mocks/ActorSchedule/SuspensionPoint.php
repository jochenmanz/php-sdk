<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

final readonly class SuspensionPoint
{
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $point,
        public array $context,
        public int $sequence,
    ) {}

    public function describe(): string
    {
        return "{$this->point}#{$this->sequence}";
    }
}
