<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use InvalidArgumentException;

/**
 * Typed configuration for HTTP middleware stacks.
 */
class HttpMiddlewareConfiguration
{
    /**
     * @param IRequestMiddleware[] $requestMiddleware
     * @param IResponseMiddleware[] $responseMiddleware
     *
     * @throws InvalidArgumentException If validation fails
     */
    public function __construct(
        public readonly array $requestMiddleware = [],
        public readonly array $responseMiddleware = [],
    ) {
        $this->validate();
    }

    private function validate(): void
    {
        foreach ($this->requestMiddleware as $index => $middleware) {
            if (!$middleware instanceof IRequestMiddleware) {
                throw new InvalidArgumentException(
                    "Request middleware at index {$index} must implement "
                    . IRequestMiddleware::class
                    . ', got '
                    . get_debug_type($middleware),
                );
            }
        }

        foreach ($this->responseMiddleware as $index => $middleware) {
            if (!$middleware instanceof IResponseMiddleware) {
                throw new InvalidArgumentException(
                    "Response middleware at index {$index} must implement "
                    . IResponseMiddleware::class
                    . ', got '
                    . get_debug_type($middleware),
                );
            }
        }
    }
}
