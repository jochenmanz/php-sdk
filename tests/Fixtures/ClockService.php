<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

interface ClockService
{
    public function now(): string;
}
