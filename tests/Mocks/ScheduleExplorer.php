<?php

declare(strict_types=1);

namespace Dapr\Mocks;

use Closure;
use Dapr\Mocks\ActorSchedule\ScheduleChoice;
use Dapr\Mocks\ActorSchedule\ScheduleFailure;
use Dapr\Mocks\ActorSchedule\ScheduleReport;
use Dapr\Mocks\ActorSchedule\ScheduleSession;
use Throwable;

/**
 * Deterministic Fiber schedule driver and bounded-preemption schedule explorer.
 *
 * Scenarios build a fresh isolated world per schedule replay and spawn named Fibers on the provided
 * {@see ScheduleSession}. Each seam point reached inside a Fiber yields control to the explorer, which
 * systematically explores interleavings up to `$preemptionBound` preemptions (and optional Fiber abandonment)
 * and checks `$properties` at quiescence.
 */
final class ScheduleExplorer
{
    /**
     * Create a fresh step-by-step schedule session.
     *
     * @param ?Closure(string): void $onFiberUnwound
     */
    public static function session(?Closure $onFiberUnwound = null): ScheduleSession
    {
        return new ScheduleSession($onFiberUnwound);
    }

    /**
     * Replay a single concrete schedule from scratch.
     *
     * @template TContext
     *
     * @param Closure(ScheduleSession): TContext          $scenario
     * @param list<ScheduleChoice>                        $choices
     * @param ?Closure(TContext, ScheduleSession): void   $properties
     *
     * @return array{context: TContext, session: ScheduleSession}
     */
    public function replay(Closure $scenario, array $choices, ?Closure $properties = null): array
    {
        $session = new ScheduleSession();
        $context = $scenario($session);
        foreach ($choices as $choice) {
            $this->applyChoice($session, $choice);
        }

        if ($properties !== null) {
            $properties($context, $session);
        }

        return ['context' => $context, 'session' => $session];
    }

    /**
     * Explore Fiber interleavings with depth-first bounded preemptions, replaying from scratch at branch points.
     *
     * @template TContext
     *
     * @param Closure(ScheduleSession): TContext        $scenario
     * @param Closure(TContext, ScheduleSession): void  $properties
     */
    public function explore(
        Closure $scenario,
        Closure $properties,
        int $preemptionBound = 2,
        bool $allowAbandon = false,
        int $maxSchedules = 500,
        bool $stopOnFirstFailure = true,
    ): ScheduleReport {
        $schedulesExplored = 0;
        $truncated = false;
        /** @var list<ScheduleFailure> $failures */
        $failures = [];

        $search = function (array $prefix) use (
            &$search,
            &$schedulesExplored,
            &$truncated,
            &$failures,
            $scenario,
            $properties,
            $preemptionBound,
            $allowAbandon,
            $maxSchedules,
            $stopOnFirstFailure,
        ): void {
            if ($stopOnFirstFailure && $failures !== []) {
                return;
            }
            if ($schedulesExplored >= $maxSchedules) {
                $truncated = true;

                return;
            }

            $session = new ScheduleSession();
            $context = $scenario($session);
            $lastFiber = null;
            $preemptions = 0;

            /** @var list<ScheduleChoice> $prefix */
            foreach ($prefix as $choice) {
                $preemptions = $this->nextPreemptions($session, $lastFiber, $choice, $preemptions);
                $this->applyChoice($session, $choice);
                $lastFiber = $choice->isAbandon() ? null : $choice->fiber;
            }

            // Follow single-branch deterministic continuations in place without extra replays.
            while (true) {
                $candidates = $this->candidates($session, $lastFiber, $preemptions, $preemptionBound, $allowAbandon);
                if ($candidates === []) {
                    ++$schedulesExplored;
                    try {
                        $properties($context, $session);
                    } catch (Throwable $error) {
                        $failures[] = new ScheduleFailure($prefix, $session->trace(), $error);
                    }

                    return;
                }

                if (count($candidates) === 1) {
                    $choice = $candidates[0];
                    $preemptions = $this->nextPreemptions($session, $lastFiber, $choice, $preemptions);
                    $this->applyChoice($session, $choice);
                    $prefix[] = $choice;
                    $lastFiber = $choice->isAbandon() ? null : $choice->fiber;

                    continue;
                }

                // Release this replay's live Fibers cleanly before recursing into child branches.
                unset($session, $context);
                gc_collect_cycles();

                foreach ($candidates as $choice) {
                    if ($stopOnFirstFailure && $failures !== []) {
                        return;
                    }
                    if ($schedulesExplored >= $maxSchedules) {
                        $truncated = true;

                        return;
                    }

                    $search([...$prefix, $choice]);
                }

                return;
            }
        };

        $search([]);

        return new ScheduleReport($schedulesExplored, $truncated, $failures);
    }

    /**
     * @return list<ScheduleChoice>
     */
    private function candidates(
        ScheduleSession $session,
        ?string $lastFiber,
        int $preemptions,
        int $preemptionBound,
        bool $allowAbandon,
    ): array {
        $runnable = $session->runnableFibers();
        if ($runnable === []) {
            return [];
        }

        $choices = [];
        foreach ($runnable as $fiber) {
            $step = ScheduleChoice::step($fiber);
            if ($this->nextPreemptions($session, $lastFiber, $step, $preemptions) <= $preemptionBound) {
                $choices[] = $step;
            }
        }

        if ($allowAbandon) {
            foreach ($session->suspendedFibers() as $fiber) {
                $abandon = ScheduleChoice::abandon($fiber);
                if ($this->nextPreemptions($session, $lastFiber, $abandon, $preemptions) <= $preemptionBound) {
                    $choices[] = $abandon;
                }
            }
        }

        return $choices;
    }

    private function nextPreemptions(
        ScheduleSession $session,
        ?string $lastFiber,
        ScheduleChoice $choice,
        int $preemptions,
    ): int {
        if ($choice->isAbandon()) {
            return $preemptions + 1;
        }

        if ($lastFiber !== null && $choice->fiber !== $lastFiber && $session->isSuspended($lastFiber)) {
            return $preemptions + 1;
        }

        return $preemptions;
    }

    private function applyChoice(ScheduleSession $session, ScheduleChoice $choice): void
    {
        if ($choice->isAbandon()) {
            $session->abandon($choice->fiber);

            return;
        }

        $session->step($choice->fiber);
    }
}
