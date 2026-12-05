<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * Per-fiber state that tasks inherit from the fiber that created them, such as the actor reentrancy token.
 *
 * @template TSnapshot
 *
 * @internal
 */
interface ContextCarrier
{
    /**
     * @return TSnapshot the state of the current fiber
     */
    public function snapshot(): mixed;

    /**
     * Makes the current fiber's state the snapshot.
     *
     * @param TSnapshot $snapshot
     */
    public function restore(mixed $snapshot): void;
}
