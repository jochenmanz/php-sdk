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
    public function tick(): void;

    public function inFlight(): int;
}
