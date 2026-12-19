<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;

/**
 * Exclusive ticket authorizing deactivation and cache clearing for an unheld instance on a vacant key.
 *
 * @internal
 */
final readonly class EvictTicket
{
    public function __construct(
        public string $key,
        public int $gen,
        public ActorReference $reference,
    ) {}
}
