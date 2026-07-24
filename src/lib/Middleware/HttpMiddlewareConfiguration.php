<?php

declare(strict_types=1);

namespace Dapr\Middleware;

/**
 * Typed configuration for HTTP middleware stacks.
 */
class HttpMiddlewareConfiguration
{
    /**
     * @param IRequestMiddleware[] $requestMiddleware
     * @param IResponseMiddleware[] $responseMiddleware
     */
    public function __construct(
        public readonly array $requestMiddleware = [],
        public readonly array $responseMiddleware = [],
    ) {}
}
