<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\KeyLedger;

use Dapr\Actors\ActorState;

final class KeyLedgerTestState extends ActorState
{
    public ?string $value = null;
}
