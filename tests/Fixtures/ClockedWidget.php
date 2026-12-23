<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures;

final class ClockedWidget
{
    public function __construct(
        public readonly string $id,
        public readonly ClockService $clock,
        public readonly string $suffix = 'default',
    ) {}
}
