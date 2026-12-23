<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use InvalidArgumentException;

final class HttpMiddlewareConfiguration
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
     * Returns the default middleware stack. `ActorToken` runs on both request and response, so the same instance
     * (and `ReentrancyTokenContext`) must serve both sides; frameworks may pass their own instances to keep them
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
        // @mago-expect analysis:mixed-assignment — iteration intentionally accepts untrusted elements before interface validation.
        foreach ($this->requestMiddleware as $index => $middleware) {
            if (!$middleware instanceof RequestMiddleware) {
                throw new InvalidArgumentException(
                    "Request middleware at index {$index} must implement " . RequestMiddleware::class . ', got '
                        . get_debug_type($middleware),
                );
            }
        }

        // @mago-expect analysis:mixed-assignment — iteration intentionally accepts untrusted elements before interface validation.
        foreach ($this->responseMiddleware as $index => $middleware) {
            if (!$middleware instanceof ResponseMiddleware) {
                throw new InvalidArgumentException(
                    "Response middleware at index {$index} must implement " . ResponseMiddleware::class . ', got '
                        . get_debug_type($middleware),
                );
            }
        }
    }
}
