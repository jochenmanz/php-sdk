<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorReference;

/**
 * @internal
 */
final readonly class Evicting
{
    public function __construct(
        public int $gen,
        public ActorReference $reference,
        public Actor $actor,
    ) {}
}
