<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Context provided to workflow orchestrators during execution.
 *
 * This context allows workflows to call activities, create timers,
 * wait for external events, and manage workflow state.
 */
class WorkflowContext
{
    private OrchestrationExecutor $executor;

    public function __construct(
        private readonly string $instanceId,
    ) {
        $this->executor = new OrchestrationExecutor($instanceId);
    }

    /**
     * Get the workflow instance ID.
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * Call an activity by name and return its result.
     *
     * @param string $name Activity name
     * @param mixed  $input Input to pass to the activity
     * @return mixed Activity result
     */
    public function callActivity(string $name, mixed $input = null): mixed
    {
        return $this->executor->scheduleTask($name, $input);
    }

    /**
     * Create a timer that fires after the specified delay.
     *
     * @param int $seconds Number of seconds to wait
     */
    public function createTimer(int $seconds): mixed
    {
        return $this->executor->createTimer($seconds);
    }

    /**
     * Wait for an external event.
     *
     * @param string $eventName Event name to wait for
     * @param int    $timeout   Optional timeout in seconds (0 = no timeout)
     * @return mixed Event data
     */
    public function waitForExternalEvent(string $eventName, int $timeout = 0): mixed
    {
        return $this->executor->waitForEvent($eventName, $timeout);
    }

    /**
     * Set the custom status for the workflow.
     */
    public function setCustomStatus(mixed $status): void
    {
        $this->executor->setCustomStatus($status);
    }

    /**
     * Get the custom status for the workflow.
     */
    public function getCustomStatus(): mixed
    {
        return $this->executor->getCustomStatus();
    }

    /**
     * Continue the workflow as a new instance (fan-out pattern).
     *
     * @param mixed $newInput Input for the new workflow instance
     */
    public function continueAsNew(mixed $newInput): never
    {
        throw new ContinueAsNewException($newInput);
    }

    /**
     * Get the internal executor (for replay).
     */
    public function getExecutor(): OrchestrationExecutor
    {
        return $this->executor;
    }
}

/**
 * Exception thrown when a workflow calls continueAsNew.
 */
class ContinueAsNewException extends \RuntimeException
{
    public function __construct(
        public readonly mixed $newInput,
    ) {
        parent::__workflow('Workflow continuing as new instance');
    }
}
