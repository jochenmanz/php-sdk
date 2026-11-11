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
     * @param array<array-key, mixed> $requestMiddleware
     * @param array<array-key, mixed> $responseMiddleware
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
        // @mago-expect analysis:mixed-assignment — Iteration intentionally accepts untrusted elements before interface validation.
        foreach ($this->requestMiddleware as $index => $middleware) {
            if (!$middleware instanceof IRequestMiddleware) {
                throw new InvalidArgumentException(
                    "Request middleware at index {$index} must implement " . IRequestMiddleware::class . ', got '
                        . get_debug_type($middleware),
                );
            }
        }

        // @mago-expect analysis:mixed-assignment — Iteration intentionally accepts untrusted elements before interface validation.
        foreach ($this->responseMiddleware as $index => $middleware) {
            if (!$middleware instanceof IResponseMiddleware) {
                throw new InvalidArgumentException(
                    "Response middleware at index {$index} must implement " . IResponseMiddleware::class . ', got '
                        . get_debug_type($middleware),
                );
            }
        }
    }
}
