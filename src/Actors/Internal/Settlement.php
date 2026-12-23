<?php

declare(strict_types=1);

namespace Dapr\Actors\Internal;

use Dapr\Actors\ActorState;
use Dapr\Actors\ActorStateManager;
use Dapr\Exceptions\IllegalStateTransition;
use Dapr\Exceptions\TaskCancelled;
use Throwable;

/**
 * Ends turns: commits or rolls back the states and clears the cache, as {@see KeyLedger} decides.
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

    /** Rolls back. The caller throws the turn's own failure, so any further one is dropped, except a cancellation. */
    public function leaveFailedTurn(TurnTicket $ticket): void
    {
        $decision = $this->ledger->leaveTurn($ticket, TurnExit::Threw);
        if ($decision instanceof NestedRollbackTicket) {
            $decision = $this->rollBackNestedTurn($decision);
        }

        if ($decision instanceof SettleTicket) {
            $this->settle($decision);
        }
    }

    /**
     * Commits when this was the outermost turn.
     *
     * @throws IllegalStateTransition when a nested turn unwound or could not be rolled back
     * @throws Throwable when the commit, or clearing the cache, fails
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

        $error = $this->settle($decision);
        if ($error !== null) {
            throw $error;
        }

        if ($decision->op === SettleOp::RollBack) {
            throw new IllegalStateTransition(
                'Actor turn cannot commit because a nested turn unwound or failed rollback',
            );
        }
    }

    /**
     * Returns the clearing error instead of throwing it: the caller decides whether a primary failure takes precedence.
     *
     * @throws TaskCancelled which takes precedence over the failure that led to clearing
     */
    public function clear(ClearTicket $ticket): ?Throwable
    {
        $error = null;
        try {
            try {
                $this->stateManager->clearCache($ticket->reference);
            } catch (Throwable $clearError) {
                $error = $clearError;
            }
            $this->ledger->finishClear($ticket, ok: $error === null);
        } finally {
            $this->ledger->unwind($ticket);
        }

        return $error instanceof TaskCancelled ? throw $error : $error;
    }

    private function rollBackNestedTurn(NestedRollbackTicket $ticket): ?SettleTicket
    {
        try {
            return $this->ledger->finishNestedRollback($ticket, $this->stateManager->rollBack($ticket->states));
        } finally {
            $this->ledger->unwind($ticket);
        }
    }

    /**
     * @return ?Throwable the failure of the commit, or else of clearing the cache
     */
    private function settle(SettleTicket $ticket): ?Throwable
    {
        try {
            $isCommit = $ticket->op === SettleOp::Commit;
            $commitError = $isCommit ? $this->commit($ticket->states) : null;
            $clearTicket = $this->ledger->finishSettle(
                $ticket,
                ok: $isCommit ? $commitError === null : $this->stateManager->rollBack($ticket->states),
                cacheClean: !$isCommit || $this->areCachesClean($ticket->states),
            );
        } finally {
            $this->ledger->unwind($ticket);
        }

        $clearError = $clearTicket !== null ? $this->clear($clearTicket) : null;

        return $commitError ?? $clearError;
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function commit(array $states): ?Throwable
    {
        try {
            $this->stateManager->commit($states);

            return null;
        } catch (Throwable $error) {
            $this->stateManager->rollBack($states);

            return $error;
        }
    }

    /**
     * @param array<string, ActorState> $states
     */
    private function areCachesClean(array $states): bool
    {
        return array_all($states, static fn(ActorState $state): bool => $state->isLastCommitCacheClean());
    }
}
