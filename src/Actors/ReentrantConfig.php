<?php

declare(strict_types=1);

namespace Dapr\Actors;

class ReentrantConfig
{
    public function __construct(
        public ?int $maxStackDepth = null,
    ) {}
}
