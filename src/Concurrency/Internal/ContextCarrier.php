<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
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
     * @param TSnapshot $snapshot
     */
    public function restore(mixed $snapshot): void;
}
