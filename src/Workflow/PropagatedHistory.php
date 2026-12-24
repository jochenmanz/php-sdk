<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * The recorded steps of a workflow that shared them with the activity or child workflow it called.
 */
final readonly class PropagatedHistory
{
    /**
     * @internal
     *
     * @param string $appId app that runs the workflow
     * @param list<HistoryEvent> $events oldest first; the call that shared them is one of the last
     */
    public function __construct(
        public string $appId,
        public string $instanceId,
        public string $workflowName,
        public array $events,
    ) {}

    /**
     * The completion of the last call of an activity or child workflow, whose result is in
     * {@see HistoryEvent::getResult()}. Null when there was no such call, or when the last one failed or has not ended.
     */
    public function completionOf(string $name): ?HistoryEvent
    {
        $call = array_find(
            array_reverse($this->events),
            static fn(HistoryEvent $event): bool => (
                $event->name === $name
                && in_array($event->type, ['taskScheduled', 'childWorkflowInstanceCreated'], true)
            ),
        );

        return $call === null
            ? null
            : array_find(
                $this->events,
                static fn(HistoryEvent $event): bool => (
                    $event->scheduledId === $call->id
                    && in_array($event->type, ['taskCompleted', 'childWorkflowInstanceCompleted'], true)
                ),
            );
    }
}
