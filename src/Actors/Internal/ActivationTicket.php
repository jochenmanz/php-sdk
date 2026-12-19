<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;

/**
 * @internal
 */
final readonly class ActivationTicket
{
    public function __construct(
        public string $key,
        public int $gen,
        public ActorReference $reference,
        public bool $clearFirst,
    ) {}
}
