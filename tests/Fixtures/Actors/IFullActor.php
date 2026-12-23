<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\Actors;

use Dapr\Actors\Actor;

interface IFullActor extends Actor
{
    public function count(?int $by = null): int;

    public function same(): self;

    public function reset(): void;
}
