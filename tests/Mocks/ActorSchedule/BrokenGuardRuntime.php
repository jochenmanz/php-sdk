<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Dapr\Actors\ActorReference;
use Dapr\Actors\Internal\ActorRuntime;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\SettleOp;
use Dapr\Actors\Internal\Settling;

/** Deliberately bypasses settlement admission to check the schedule harness's lost-write oracle. */
final class BrokenGuardRuntime extends ActorRuntime
{
    #[\Override]
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        $ledger = new \ReflectionProperty(ActorRuntime::class, 'ledger')->getValue($this);
        $slot = $ledger->slot(KeyLedger::keyOf($reference));
        if ($slot instanceof Settling && $slot->ticket->op === SettleOp::Commit) {
            return $loan($slot->actor());
        }
        return parent::resolveActor($reference, $loan);
    }
}
