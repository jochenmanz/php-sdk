<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Throwable;

final readonly class FiberThrown
{
    public function __construct(
        public Throwable $error,
    ) {}
}
