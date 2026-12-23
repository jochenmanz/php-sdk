<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\FiberLocal;

/**
 * Captures per-fiber SDK context (such as the actor reentrancy token) for propagation into another fiber.
 *
 * Tasks created by {@see Concurrent::all()} and {@see Concurrent::race()} inherit it automatically. Fibers created
 * outside the SDK (host-loop `async()`, `new Fiber`, coroutines) do not, so capture the context before spawning
 * and run the body inside it:
 *
 * ```php
 * $context = Concurrent::capture();
 * async(fn() => $context->run(fn() => $client->actor->...));
 * ```
 */
final readonly class Context
{
    /** @var list<array{FiberLocal<mixed>, mixed}> */
    private array $values;

    /**
     * Captures the context of the current fiber, as {@see Concurrent::capture()} does.
     */
    public function __construct()
    {
        $this->values = FiberLocal::captureAll();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public function run(\Closure $work): mixed
    {
        $before = FiberLocal::captureAll();
        FiberLocal::restoreAll($this->values);
        try {
            return $work();
        } finally {
            FiberLocal::restoreAll($before);
        }
    }
}
