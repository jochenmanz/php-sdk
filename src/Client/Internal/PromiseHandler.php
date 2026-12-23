<?php

declare(strict_types=1);

namespace Dapr\Client\Internal;

use GuzzleHttp\Promise\PromiseInterface;

/**
 * @internal shared by the client handlers
 */
final class PromiseHandler
{
    /**
     * @template TIn
     * @template T
     *
     * @param PromiseInterface<TIn, mixed> $promise
     * @param (callable(TIn): T)|null $map transforms the fulfilled value (pass-through when null)
     * @param (callable(\Throwable): T)|null $recover handles or rethrows failures (propagates when null)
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
