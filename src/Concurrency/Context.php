<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\ContextCarrier;
use Dapr\Concurrency\Internal\ContextRegistry;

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
    /**
     * @param list<array{ContextCarrier<mixed>, mixed}> $snapshots
     */
    private function __construct(
        private array $snapshots,
    ) {}

    /**
     * @internal use {@see Concurrent::capture()}
     */
    public static function current(): self
    {
        return new self(array_map(static fn(ContextCarrier $carrier): array => [
            $carrier,
            $carrier->snapshot(),
        ], ContextRegistry::carriers()));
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
        $before = self::current();
        $this->apply();
        try {
            return $work();
        } finally {
            $before->apply();
        }
    }

    /**
     * @internal
     */
    public function apply(): void
    {
        // @mago-expect analysis:mixed-assignment — each snapshot has the type its own carrier declared
        foreach ($this->snapshots as [$carrier, $snapshot]) {
            $carrier->restore($snapshot);
        }
    }
}
