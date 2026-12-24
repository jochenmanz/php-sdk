<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorReference;
use Dapr\Concurrency\Internal\Await;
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
            if ($this->rollBack($decision->states)) {
                $this->ledger->finishNestedRollback($decision);
            }
        } finally {
            $this->ledger->unwind($decision);
        }
    }

    /**
     * Commits, unless the outermost turn is still open and does it later.
     *
     * @throws IllegalStateTransition when an overlapping turn has left the states unusable, or is saving them, or when a nested
     *                                turn has undone changes and the actor may not know
     * @throws Throwable when the commit fails
     */
    public function leaveReturnedTurn(TurnTicket $ticket): void
    {
        // If it cannot wait for the commit of another turn, this one fails.
        Await::until(fn(): bool => !$this->ledger->slot($ticket->key) instanceof Settling);
        if ($ticket->outgoingCalls?->reportedEveryFailure() === false) {
            $this->leaveFailedTurn($ticket);

            throw new IllegalStateTransition(
                'A nested call of the actor failed and undid the unsaved changes, and it is not certain that this call learned of it',
            );
        }
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Returned);
        if ($decision instanceof PoisonedTurn) {
            throw new IllegalStateTransition(
                'Actor turn cannot complete because an overlapping turn failed, unwound or was still being saved',
            );
        }

        if (!$decision instanceof SettleTicket) {
            return;
        }

        try {
            $decision->states->save();
            if ($this->hasOpenTurns($decision) || $this->undoLateWrites($decision->states, $ticket->reference)) {
                $this->ledger->finishSettle($decision);
            }
        } finally {
            $this->ledger->unwind($decision);
        }
    }

    /** Their next commit saves what this one has missed. */
    private function hasOpenTurns(SettleTicket $ticket): bool
    {
        $slot = $this->ledger->slot($ticket->key);

        return $slot instanceof Settling && !$slot->active->isIdle();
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
