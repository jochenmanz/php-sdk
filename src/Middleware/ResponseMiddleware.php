<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\ResponseInterface;

/**
 * Runs on every response to the sidecar, errors included.
 */
interface ResponseMiddleware
{
    public function response(ResponseInterface $response): ResponseInterface;
}
