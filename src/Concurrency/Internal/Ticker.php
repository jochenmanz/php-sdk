<?php

declare(strict_types=1);

namespace Dapr\Concurrency\Internal;

/**
 * @internal
 */
interface Ticker
{
    public function tick(): void;

    public function inFlight(): int;
}
