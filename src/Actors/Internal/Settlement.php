<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Exceptions\IllegalStateTransition;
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
        private ActorStateManager $stateManager,
    ) {}

    /** The caller throws the turn's own failure, so a failed rollback only fails the enclosing turns. */
    public function leaveFailedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Threw);
        if (!$decision instanceof NestedRollbackTicket) {
            return;
        }

        try {
            $this->ledger->finishNestedRollback($decision, $this->stateManager->rollBack($decision->states));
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
            $this->stateManager->commit($decision->states);
            $this->ledger->finishSettle($decision);
        } finally {
            $this->ledger->unwind($decision);
        }
    }
}
