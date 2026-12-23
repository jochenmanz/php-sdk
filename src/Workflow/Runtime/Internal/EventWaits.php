<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use Dapr\Workflow\Runtime\Action\CreateEventTimeout;
use Dapr\Workflow\Runtime\Action\OrchestrationAction;
use Dapr\Workflow\Runtime\EventWaitTask;
use Dapr\Workflow\Runtime\ExternalEventTimeoutException;
use Dapr\Workflow\Runtime\ReplayState;
use Dapr\Workflow\Runtime\TaskKind;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Matches the waits of a workflow with the events it has received, and with the timers that limit them.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — an event and a timer compete for each wait
final readonly class EventWaits
{
    public function __construct(
        private ReplayState $state,
        private TaskSchedule $schedule,
    ) {}

    /**
     * Wait for an external event, optionally scheduling a timer to bound the wait.
     */
    public function waitForEvent(string $eventName, ?int $timeoutSeconds = null): EventWaitTask
    {
        if ($timeoutSeconds !== null && $timeoutSeconds < 0) {
            throw new InvalidArgumentException('Event timeout must be a non-negative number of seconds.');
        }

        $deadline = null;
        $key = ReplayState::eventKey($eventName);
        $timer = null;
        if ($timeoutSeconds !== null) {
            $deadline = TimerRange::after($this->state->now(), $timeoutSeconds);
            TimerRange::assertContains($deadline);
            if (!$this->hasEarlyEvent($key, count($this->state->pendingWaits[$key] ?? []))) {
                $timer = $this->eventTimer($eventName, $deadline);
            }
        }
        $wait = new EventWaitTask($eventName, $timer, $deadline);
        $this->state->pendingWaits[$key][spl_object_id($wait)] = $wait;
        return $wait;
    }

    /**
     * An event wait resolves when its event is raised or its timeout timer fires, whichever has
     * the earlier history position. The oldest unconsumed event goes to the first pending wait
     * for that name in child order, so a wait that timed out before the event arrived leaves it
     * to the next one.
     *
     * @param array<string, true> $waitingForEvent
     */
    public function transition(EventWaitTask $wait, array &$waitingForEvent): ?Transition
    {
        $next = null;

        $key = ReplayState::eventKey($wait->name);
        $event = ($waitingForEvent[$key] ?? null) !== null ? null : $this->state->receivedEvents[$key][0] ?? null;
        $waitingForEvent[$key] = true;
        if ($event !== null) {
            $next = new Transition($event['at']->order, function () use ($wait, $event, $key): void {
                array_shift($this->state->receivedEvents[$key]);
                $wait->complete($event['value'], $event['at']);
                unset($this->state->pendingWaits[$key][spl_object_id($wait)]);
                $this->restoreTimeouts($key);
            });
        }

        $timeout = $wait->timeoutTaskId !== null
            ? $this->state->completedTaskResults[$wait->timeoutTaskId] ?? null
            : null;
        if ($timeout !== null && ($next === null || $timeout['at']->order < $next->order)) {
            $exception = new ExternalEventTimeoutException($wait->name);
            $next = new Transition($timeout['at']->order, function () use ($key, $wait, $exception, $timeout): void {
                unset($this->state->pendingWaits[$key][spl_object_id($wait)]);
                $wait->fail($exception::class, $exception->getMessage(), $exception, $timeout['at']);
            });
        }

        return $next;
    }

    /**
     * A composite claims events in child order. After a claim, check the remaining
     * waits against the remaining FIFO in creation order, just as at registration.
     * A timed-out wait leaves the FIFO intact and cannot displace another wait.
     */
    private function restoreTimeouts(string $key): void
    {
        $position = 0;
        foreach ($this->state->pendingWaits[$key] as $pending) {
            if (
                $pending->deadline !== null
                && $pending->timeoutTaskId === null
                && !$this->hasEarlyEvent($key, $position)
            ) {
                $pending->arm($this->eventTimer($pending->name, $pending->deadline));
            }
            $position++;
        }
    }

    private function eventTimer(string $eventName, DateTimeImmutable $deadline): int
    {
        return $this->schedule->allocate(
            TaskKind::Timer,
            'externalEvent:' . ReplayState::eventKey($eventName),
            static fn(): OrchestrationAction => new CreateEventTimeout($deadline, $eventName),
        );
    }

    /**
     * Whether an unconsumed event is already present in history when the orchestrator reaches the wait,
     * eliminating the need for a timeout timer. Earlier pending waits for the same event each claim one
     * buffered event, whether timed or untimed.
     *
     * Relying on history order alone keeps this decision consistent across the initial run and replays,
     * regardless of delivery markers. On the initial run, nothing is recorded at the wait's sequence ID
     * yet, so the wait is early if an unclaimed event exists. On replay, the candidate event is early only
     * if it precedes whatever history recorded at that ID (the wait's own timer, or a later task if the wait
     * was early) and everything after it: a postponed continue-as-new leaves the wait's timer out of history.
     */
    private function hasEarlyEvent(string $key, int $claimed): bool
    {
        $candidate = $this->state->receivedEvents[$key][$claimed] ?? null;
        if ($candidate === null) {
            return false;
        }

        return array_all(
            $this->state->scheduled,
            fn(array $recorded, int $id): bool => (
                $id < $this->state->nextTaskId
                || $candidate['at']->order < $recorded['order']
            ),
        );
    }
}
