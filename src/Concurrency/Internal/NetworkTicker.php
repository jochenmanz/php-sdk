<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * A {@see Ticker} that can sleep until its connections have something to report, so that the scheduler neither polls an
 * idle connection nor delays an answer that has arrived.
 *
 * @internal
 */
interface NetworkTicker extends Ticker
{
    /** Waits until the next {@see tick()} may achieve something, for at most the given time. */
    public function wait(float $seconds): void;
}
