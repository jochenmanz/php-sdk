<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\RequestInterface;

interface RequestMiddleware
{
    /**
     * @param RequestInterface $request The request to modify
     *
     * @return RequestInterface The new request
     */
    public function request(RequestInterface $request): RequestInterface;
}
