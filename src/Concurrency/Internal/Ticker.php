<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
interface Ticker
{
    /** Does what is possible now, without waiting for more. */
    public function tick(): void;

    public function inFlight(): int;
}
