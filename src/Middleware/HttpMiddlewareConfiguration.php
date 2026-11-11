<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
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

    /**
     * The stack the SDK runs unless told otherwise. The actor token middleware sits on both sides, so one instance
     * (and so one `ReentrancyTokenContext`) must serve them; a framework passes its own instances to keep them
     * replaceable.
     */
    public static function defaults(
        ActorToken $reentrancy,
        Tracing $tracing = new Tracing(),
        TokenAuth $tokenAuth = new TokenAuth(),
        ApplicationJson $applicationJson = new ApplicationJson(),
    ): self {
        return new self(requestMiddleware: [$tracing, $tokenAuth, $reentrancy], responseMiddleware: [
            $applicationJson,
            $reentrancy,
        ]);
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
