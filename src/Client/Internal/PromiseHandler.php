<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Promise\PromiseInterface;

/**
 * Maps the outcome of a sidecar call to a handler's result type, keeping the promise's type visible to static
 * analysis. Failures arrive already mapped to the SDK's exceptions by the {@see \Dapr\Client\Transport\SidecarTransport}.
 *
 * @internal shared by the client handlers
 */
final class PromiseHandler
{
    /**
     * @template TIn
     * @template T
     *
     * @param PromiseInterface<TIn, mixed> $promise
     * @param (callable(TIn): T)|null $map maps the fulfilled value; without one it passes through unchanged
     * @param (callable(\Throwable): T)|null $recover turns a failure into a result, or rethrows it; without one the
     *                                               failure propagates
     *
     * @return ($map is null ? PromiseInterface<TIn, mixed> : PromiseInterface<T, mixed>)
     */
    public static function handle(
        PromiseInterface $promise,
        ?callable $map = null,
        ?callable $recover = null,
    ): PromiseInterface {
        return $promise->then($map, $recover);
    }
}
