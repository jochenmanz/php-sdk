<?php

declare(strict_types=1);

namespace Dapr\Concurrency;

use Dapr\Concurrency\Internal\ContextCarrier;
use Dapr\Concurrency\Internal\ContextRegistry;

/**
 * The SDK state of one fiber, such as the actor reentrancy token, captured to be used in another.
 *
 * Tasks of {@see Concurrent::all()} and {@see Concurrent::race()} inherit it automatically. A fiber the SDK did not
 * create (`async()` of a host
 * library, `new Fiber`, a coroutine) does not, so capture it where the work starts and run the work inside it:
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
     * Runs the closure with this context, then puts back what the current fiber had before.
     *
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
     * Makes this context the current fiber's.
     *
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
