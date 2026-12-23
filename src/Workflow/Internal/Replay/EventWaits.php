<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\ExternalEventTimeoutException;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\History\EventRaised;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\Task\EventWaitTask;
use Dapr\Workflow\Internal\Task\TaskResolution;
use Dapr\Workflow\TaskKind;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Matches the waits of a workflow with the events it has received, and with the timers that limit them.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity — an event and a timer compete for each wait
final class EventWaits
{
    /**
     * Unconsumed events, oldest first, by {@see EventRaised::key()}.
     *
     * @var array<string, list<array{value: mixed, at: TaskResolution, event: HistoryEvent}>>
     */
    private array $events;

    /** @var array<string, array<int, EventWaitTask>> pending waits in creation order, by {@see EventRaised::key()} */
    private array $waits = [];

    public function __construct(
        private readonly RecordedHistory $history,
        private readonly ReplayClock $clock,
        private readonly TaskSchedule $schedule,
    ) {
        $this->events = $history->raisedEvents;
    }

    /**
     * @return list<HistoryEvent> in the order they arrived
     */
    public function unconsumed(): array
    {
        $events = array_merge(...array_values($this->events));
        usort($events, static fn(array $a, array $b): int => $a['at']->order <=> $b['at']->order);

        return array_column($events, 'event');
    }

    /**
     * Wait for an external event, optionally scheduling a timer to bound the wait.
     */
    public function waitForEvent(string $eventName, ?int $timeoutSeconds = null): EventWaitTask
    {
        if ($timeoutSeconds !== null && $timeoutSeconds < 0) {
            throw new InvalidArgumentException('Event timeout must be a non-negative number of seconds.');
        }

        $key = EventRaised::key($eventName);
        $deadline = null;
        $timer = null;
        if ($timeoutSeconds !== null) {
            $deadline = TimerRange::after($this->clock->now(), $timeoutSeconds);
            TimerRange::assertContains($deadline);
            if (!$this->hasEarlyEvent($key, count($this->waits[$key] ?? []))) {
                $timer = $this->eventTimer($eventName, $deadline);
            }
        }
        $wait = new EventWaitTask($eventName, $timer, $deadline);
        $this->waits[$key][spl_object_id($wait)] = $wait;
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
        $key = EventRaised::key($wait->name);
        $event = array_key_exists($key, $waitingForEvent) ? null : $this->events[$key][0] ?? null;
        $waitingForEvent[$key] = true;
        if ($event !== null) {
            $next = new Transition($event['at']->order, function () use ($wait, $event, $key): void {
                array_shift($this->events[$key]);
                $wait->complete($event['value'], $event['at']);
                unset($this->waits[$key][spl_object_id($wait)]);
                $this->restoreTimeouts($key);
            });
        }

        $timeout = $wait->timeoutTaskId !== null ? $this->history->results[$wait->timeoutTaskId] ?? null : null;
        if ($timeout !== null && ($next === null || $timeout['at']->order < $next->order)) {
            $exception = new ExternalEventTimeoutException($wait->name);
            $next = new Transition($timeout['at']->order, function () use ($key, $wait, $exception, $timeout): void {
                unset($this->waits[$key][spl_object_id($wait)]);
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
        foreach ($this->waits[$key] as $pending) {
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
            'externalEvent:' . EventRaised::key($eventName),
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
        $candidate = $this->events[$key][$claimed] ?? null;
        if ($candidate === null) {
            return false;
        }

        return array_all(
            $this->history->scheduled,
            fn(array $recorded, int $id): bool => (
                $id < $this->schedule->nextTaskId
                || $candidate['at']->order < $recorded['order']
            ),
        );
    }
}
