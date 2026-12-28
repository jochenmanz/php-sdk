<?php

declare(strict_types=1);

namespace App\Actors;

/** Arrives as JSON; `Reading` in gateway/src/main.rs is its counterpart. */
final readonly class Reading
{
    public function __construct(
        public float $celsius,
        public \DateTimeImmutable $measuredAt,
    ) {}
}
