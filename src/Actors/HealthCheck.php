<?php

declare(strict_types=1);

namespace Dapr\Actors;

class HealthCheck
{
    public function doHealthCheck(): bool
    {
        return true;
    }
}
