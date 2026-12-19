<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\RequestInterface;

interface RequestMiddleware
{
    public function request(RequestInterface $request): RequestInterface;
}
