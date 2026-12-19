<?php

declare(strict_types=1);

namespace Dapr\Actors;

class HealthCheck
{
    /**
     * @return bool Whether the app is healthy or not
     */
    public function doHealthCheck(): bool
    {
        return true;
    }
}
