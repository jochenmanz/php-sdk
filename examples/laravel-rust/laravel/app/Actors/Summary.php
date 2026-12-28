<?php

declare(strict_types=1);

namespace App\Actors;

/** Is sent as JSON; `Summary` in gateway/src/main.rs is its counterpart. */
final readonly class Summary
{
    public function __construct(
        public string $sensor,
        public int $readings,
        public ?float $highest,
        public ?float $average,
        public ?\DateTimeImmutable $lastMeasuredAt,
    ) {}
}
