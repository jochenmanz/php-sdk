<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * Something the scheduler must poll for transfers to progress, such as the cURL multi handle of a Dapr HTTP client.
 *
 * @internal
 */
interface Ticker
{
    /** Advances the transfers, blocking for at most a short, bounded time. */
    public function tick(): void;

    /** The number of calls started through this ticker that have not settled. */
    public function inFlight(): int;
}
