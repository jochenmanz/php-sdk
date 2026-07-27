<?php

declare(strict_types=1);

namespace Dapr\Routes;

use Dapr\Actors\ActorConfig;

class ConfigRouteHandler
{
    public function __construct(
        private ActorConfig $config,
    ) {}

    public function __invoke(): ActorConfig
    {
        return $this->config;
    }
}
