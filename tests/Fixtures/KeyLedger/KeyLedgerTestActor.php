<?php

declare(strict_types=1);

namespace Dapr\Tests\Fixtures\KeyLedger;

use Dapr\Actors\Actor;

final class KeyLedgerTestActor extends Actor
{
    public function __construct(
        string $id,
        private readonly string $actorType = 'LedgerActor',
    ) {
        parent::__construct($id);
    }

    #[\Override]
    public function getType(): string
    {
        return $this->actorType;
    }
}
