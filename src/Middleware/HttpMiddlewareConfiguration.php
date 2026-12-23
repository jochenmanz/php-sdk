<?php

declare(strict_types=1);

namespace Dapr\Middleware;

use Dapr\Middleware\Defaults\ActorToken;
use Dapr\Middleware\Defaults\Response\ApplicationJson;
use Dapr\Middleware\Defaults\TokenAuth;
use Dapr\Middleware\Defaults\Tracing;
use InvalidArgumentException;

/**
 * The middleware around every callback of the sidecar, in the order in which it runs. It replaces the whole default
 * stack, token check included, so start from {@see defaults()} to add to it.
 */
final readonly class HttpMiddlewareConfiguration
{
    /** @var list<RequestMiddleware> */
    public array $requestMiddleware;

    /** @var list<ResponseMiddleware> */
    public array $responseMiddleware;

    /**
     * @param array<array-key, mixed> $requestMiddleware {@see RequestMiddleware} objects
     * @param array<array-key, mixed> $responseMiddleware {@see ResponseMiddleware} objects
     *
     * @throws InvalidArgumentException when an entry does not implement the interface
     */
    public function __construct(array $requestMiddleware = [], array $responseMiddleware = [])
    {
        $this->requestMiddleware = self::listOf(RequestMiddleware::class, 'Request', $requestMiddleware);
        $this->responseMiddleware = self::listOf(ResponseMiddleware::class, 'Response', $responseMiddleware);
    }

    /**
     * Returns the default middleware. `ActorToken` runs on both request and response, so the same instance (and
     * `ReentrancyTokenContext`) serves both sides; frameworks may pass their own instances to keep them replaceable.
     */
    public static function defaults(
        ActorToken $reentrancy,
        Tracing $tracing = new Tracing(),
        TokenAuth $tokenAuth = new TokenAuth(),
        ApplicationJson $applicationJson = new ApplicationJson(),
    ): self {
        return new self([$tracing, $tokenAuth, $reentrancy], [$applicationJson, $reentrancy]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $interface
     * @param array<array-key, mixed> $entries
     *
     * @return list<T>
     */
    private static function listOf(string $interface, string $side, array $entries): array
    {
        $middleware = [];
        // @mago-expect analysis:mixed-assignment — PHP does not enforce the element type; it is checked below
        foreach ($entries as $index => $entry) {
            $middleware[] = $entry instanceof $interface
                ? $entry
                : throw new InvalidArgumentException(
                    "{$side} middleware at index {$index} must implement {$interface}, got " . get_debug_type($entry),
                );
        }

        return $middleware;
    }
}
