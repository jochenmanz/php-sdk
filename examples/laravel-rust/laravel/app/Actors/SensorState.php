<?php

declare(strict_types=1);

namespace App\Actors;

final class SensorState
{
    public int $readings = 0;
    public float $sum = 0.0;
    public ?float $highest = null;
    public ?\DateTimeImmutable $lastMeasuredAt = null;
}
