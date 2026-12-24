<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Psr\Log\LogLevel;
use Throwable;

/**
 * Ends turns: commits or rolls back the states, as {@see KeyLedger} decides.
 *
 * Each step runs under the ticket of its exclusive phase. The `finally` block unwinds the phase when the Fiber is
 * destroyed or the step is cancelled.
 *
 * @internal
 */
final readonly class Settlement
{
    public function __construct(
        private KeyLedger $ledger,
        private RuntimeLog $log,
    ) {}

    /** The caller throws the turn's own failure, so a failed rollback only fails the enclosing turns. */
    public function leaveFailedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Threw);
        if (!$decision instanceof NestedRollbackTicket) {
            return;
        }

        try {
            $this->ledger->finishNestedRollback($decision, $this->rollBack($decision->states));
        } finally {
            $this->ledger->unwind($decision);
        }
    }

    /**
     * Commits when this was the outermost turn.
     *
     * @throws IllegalStateTransition when a nested turn unwound or could not be rolled back
     * @throws Throwable when the commit fails
     */
    public function leaveReturnedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Returned);
        if ($decision instanceof PoisonedTurn) {
            throw new IllegalStateTransition(
                'Actor turn cannot complete because a nested turn unwound or failed rollback',
            );
        }

        if (!$decision instanceof SettleTicket) {
            return;
        }

        try {
            $decision->states->save();
            if ($this->undoLateWrites($decision->states, $ticket->reference)) {
                $this->ledger->finishSettle($decision);
            }
        } finally {
            $this->ledger->unwind($decision);
        }
    }

    /** What was written during the last save is not in the store, and no later save would belong to the same call. */
    private function undoLateWrites(ActorStates $states, ActorReference $reference): bool
    {
        $late = $states->unsaved();
        if ($late === []) {
            return true;
        }

        $undone = $this->rollBack($states);
        foreach ($late as $class => $properties) {
            $this->log->log(
                LogLevel::ERROR,
                '{class} of actor {type}/{id} was changed while the call was being saved. Not saved: {properties}',
                [
                    'class' => $class,
                    'type' => $reference->actorType,
                    'id' => $reference->id,
                    'properties' => implode(', ', $properties),
                ],
            );
        }

        return $undone;
    }

    /** @throws TaskCancelled */
    private function rollBack(ActorStates $states): bool
    {
        try {
            $states->rollBack();

            return true;
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable) {
            return false;
        }
    }
}
