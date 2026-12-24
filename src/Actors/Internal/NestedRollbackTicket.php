<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

/**
 * @internal
 */
final readonly class NestedRollbackTicket
{
    public function __construct(
        public string $key,
        public ActorStates $states,
        public EnclosingCalls $enclosing,
    ) {}
}
