<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;

/**
 * Exclusive ticket authorizing cache clearing for a retiring or failed activation.
 *
 * @internal
 */
final readonly class ClearTicket
{
    public function __construct(
        public string $key,
        public int $gen,
        public ActorReference $reference,
    ) {}
}
