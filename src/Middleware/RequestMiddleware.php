<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Runs before a callback of the sidecar is served.
 */
interface RequestMiddleware
{
    public function request(ServerRequestInterface $request): ServerRequestInterface;
}
