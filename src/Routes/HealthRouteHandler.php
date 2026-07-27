<?php

declare(strict_types=1);

namespace Dapr\Routes;

use Dapr\Actors\HealthCheck;
use Psr\Http\Message\ResponseInterface;

class HealthRouteHandler
{
    public function __construct(
        private HealthCheck $check,
    ) {}

    public function __invoke(ResponseInterface $response): ResponseInterface
    {
        return $response->withStatus($this->check->doHealthCheck() ? 200 : 500);
    }
}
