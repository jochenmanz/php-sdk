<?php

declare(strict_types=1);

namespace Dapr\Mocks\ActorSchedule;

use Dapr\Actors\Actor;
use Dapr\Actors\ActorConfig;
use Dapr\Actors\ActorReference;
use Dapr\Actors\ActorRuntime;
use Dapr\Actors\ActorStateManager;
use Dapr\Actors\Internal\Active;
use Dapr\Actors\Internal\KeyLedger;
use Dapr\Actors\Internal\Retention;
use Dapr\Actors\Internal\SettleOp;
use Dapr\Actors\Internal\Settling;
use Dapr\Actors\ObjectFactory;
use Dapr\Client\Handlers\ActorHandler;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

enum BrokenGuardMode: string
{
    /** Simulates missing 011-R15 settlement admission guard: lets a turn mutate state while outermost commit runs. */
    case BypassSettlementAdmission = 'bypass_settlement_admission';

    /** Simulates missing 011-R17/R22 single-clearing ownership: overlapping deactivations both clear cache. */
    case SkipPendingClaim = 'skip_pending_claim';

    /** Simulates missing 011-R1/R24 replacement guard: late deactivation clears cache even after a replacement took the key. */
    case ClearDespiteReplacement = 'clear_despite_replacement';
}

/**
 * Test-only {@see ActorRuntime} subclass used exclusively for Spec 020 mutation checks,
 * proving the schedule harness's property assertions detect deliberately broken guards.
 */
final class BrokenGuardRuntime extends ActorRuntime
{
    private readonly ReflectionProperty $ledgerProperty;

    public function __construct(
        private readonly BrokenGuardMode $mode,
        Seams $seams,
        ActorConfig $actorConfig,
        private readonly ActorStateManager $harnessStateManager,
        ObjectFactory $factory,
        LoggerInterface $logger,
        ?ActorHandler $actorHandler = null,
    ) {
        unset($seams);
        parent::__construct($actorConfig, $harnessStateManager, $factory, $logger, $actorHandler);
        $this->ledgerProperty = new ReflectionProperty(ActorRuntime::class, 'ledger');
    }

    #[\Override]
    public function resolveActor(ActorReference $reference, callable $loan): mixed
    {
        if ($this->mode === BrokenGuardMode::BypassSettlementAdmission) {
            $slot = $this->ledger()->slot(KeyLedger::keyOf($reference));

            if ($slot instanceof Settling && $slot->op === SettleOp::Commit) {
                // Deliberately bypass the settlement refusal guard (011-R15 mutation): let the turn mutate
                // the committing activation's shared ActorState while the outermost commit is suspended in-flight.
                return $loan($slot->actor);
            }
        }

        return parent::resolveActor($reference, $loan);
    }

    #[\Override]
    public function deactivateActor(Actor $actor, ?string $actorType = null): void
    {
        $overlappingDeactivationRef = null;
        if ($this->mode === BrokenGuardMode::SkipPendingClaim) {
            $ledger = $this->ledger();
            $ownedKey = $ledger->ownerKeyOf($actor);
            $slot = $ownedKey !== null ? $ledger->slot($ownedKey) : null;
            if ($slot instanceof Active && $slot->turns > 0 && $slot->retention->atLeast(Retention::Clear)) {
                $overlappingDeactivationRef = $slot->reference;
            }
        }

        parent::deactivateActor($actor, $actorType);

        if ($this->mode === BrokenGuardMode::SkipPendingClaim && $overlappingDeactivationRef !== null) {
            // Deliberately ignore the single-clearing ownership guard (011-R17/R22 mutation): clear the key's cache
            // even though the enclosing deactivation turn owns clearing for this generation.
            $this->harnessStateManager->getCacheForActor($overlappingDeactivationRef, '')->clearActor(
                $overlappingDeactivationRef->getActorType(),
                $overlappingDeactivationRef->getActorId(),
            );

            return;
        }

        if ($this->mode !== BrokenGuardMode::ClearDespiteReplacement) {
            return;
        }

        $type = $actorType ?? ($actor instanceof SeamActor ? $actor->declaredType() : $actor->getType());
        $id = $actor instanceof SeamActor ? $actor->rawId() : (string) $actor->getId();
        $reference = new ActorReference($id, $type);
        $slot = $this->ledger()->slot(KeyLedger::keyOf($reference));

        // Deliberately ignore the replacement guard (011-R1/R24 mutation): clear the key's cache even though
        // a different replacement activation now owns it.
        if ($slot instanceof Active && $slot->actor !== $actor) {
            $this->harnessStateManager->getCacheForActor($reference, '')->clearActor($type, $id);
        }
    }

    private function ledger(): KeyLedger
    {
        /** @var KeyLedger $ledger */
        $ledger = $this->ledgerProperty->getValue($this);

        return $ledger;
    }
}
