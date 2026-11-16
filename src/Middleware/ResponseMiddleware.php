<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Psr\Http\Message\ResponseInterface;

/**
 * Interface ResponseMiddleware
 * @package Dapr\Middleware
 */
interface ResponseMiddleware
{
    /**
     * A function that intercepts a response
     *
     * @param ResponseInterface $response The response
     *
     * @return ResponseInterface The new response
     */
    public function response(ResponseInterface $response): ResponseInterface;
}
