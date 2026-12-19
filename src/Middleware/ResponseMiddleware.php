<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\ResponseInterface;

interface ResponseMiddleware
{
    public function response(ResponseInterface $response): ResponseInterface;
}
