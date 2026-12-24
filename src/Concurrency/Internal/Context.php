<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * What the SDK keeps for the current fiber, such as the reentrancy token of an actor call and the trace, for work in
 * another fiber. {@see \Dapr\Concurrency\Concurrent::bind()} is the way for applications.
 *
 * @internal
 */
final readonly class Context
{
    /** @var list<array{FiberLocal<mixed>, mixed}> */
    private array $values;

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
        $before = FiberLocal::saveAll();
        FiberLocal::restoreAll($this->values);
        try {
            return $work();
        } finally {
            FiberLocal::restoreAll($before);
        }
    }
}
