<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

final class FixedClock implements ClockService
{
    #[\Override]
    public function now(): string
    {
        return '2026-01-01';
    }
}
