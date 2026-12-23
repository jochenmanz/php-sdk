<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use Dapr\Workflow\Runtime\ReplayState;

/**
 * Everything that belongs to one run of the workflow function: its state and the parts that work on it.
 *
 * @internal
 */
final readonly class Replay
{
    public ReplayState $state;

    public TaskSchedule $schedule;

    public EventWaits $events;

    public TaskResolver $resolver;

    public function __construct(string $instanceId, string $executionId)
    {
        $this->state = new ReplayState();
        $this->schedule = new TaskSchedule($this->state, $instanceId, $executionId);
        $this->events = new EventWaits($this->state, $this->schedule);
        $this->resolver = new TaskResolver($this->state, new RetryChains($this->state, $this->schedule), $this->events);
    }
}
