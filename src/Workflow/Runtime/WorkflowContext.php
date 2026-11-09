<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Context provided to workflow orchestrators during execution.
 *
 * This context allows workflows to call activities, create timers,
 * wait for external events, and manage workflow state.
 *
 * DETERMINISM CONTRACT:
 * Orchestrator code MUST be deterministic across replays. The DurableTask runtime
 * re-executes orchestrator functions from scratch on each invocation, replaying
 * completed events inline. Non-deterministic code (time(), random_int(), getenv(),
 * file operations, etc.) will produce different results on replay, breaking the
 * workflow.
 *
 * Use the deterministic alternatives provided by this context:
 * - Use getCurrentDateTime() instead of new \DateTimeImmutable('now') or time()
 * - Use getRandomId() instead of random_int(), uniqid(), or rand()
 * - Never call non-deterministic PHP functions directly in orchestrator code
 */
// @mago-expect lint:too-many-methods — workflow authoring APIs are exposed through this context
class WorkflowContext
{
    public function __construct(
        private readonly string $instanceId,
        private readonly OrchestrationExecutor $executor,
    ) {}

    /**
     * Get the workflow instance ID.
     */
    public function getInstanceId(): string
    {
        return $this->instanceId;
    }

    /**
     * Get the current deterministic datetime for the orchestrator.
     *
     * During initial execution, returns the current time.
     * During replay, returns the same time that was used during the original execution.
     *
     * Use this instead of new \DateTimeImmutable('now') or time() in orchestrators.
     */
    public function getCurrentDateTime(): \DateTimeImmutable
    {
        return $this->executor->getCurrentDateTime();
    }

    /**
     * Generate a deterministic random ID.
     *
     * Version 1 retains legacy task-counter IDs. Version 2 produces distinct IDs
     * per call. Select the version from persisted workflow input so it cannot
     * change when replaying an existing execution.
     *
     * Use this instead of uniqid(), random_int(), or rand() in orchestrators.
     *
     * @param string $purpose A label to differentiate random IDs (e.g., 'correlation')
     */
    public function getRandomId(string $purpose = '', int $version = 1): string
    {
        return $this->executor->getRandomId($purpose, $version);
    }

    /**
     * Check if the orchestrator is currently replaying past events.
     *
     * During replay, all completed tasks are resolved inline and the generator
     * advances past them. This flag is true while processing history events.
     */
    public function isReplaying(): bool
    {
        return $this->executor->isReplaying();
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
     * Call a child workflow and wait for its result.
     *
     * The child instance ID is generated deterministically when omitted.
     */
    public function callChildWorkflow(
        string $name,
        mixed $input = null,
        ?string $instanceId = null,
        ?string $version = null,
    ): mixed {
        return $this->executor->scheduleChildWorkflow($name, $input, $instanceId, $version);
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
     * @param int|null $timeoutSeconds Optional timeout in seconds. A timeout throws
     *                                  ExternalEventTimeoutException into the orchestrator.
     * @return mixed Event data
     * @throws ExternalEventTimeoutException When the timeout expires before the event is raised.
     * @throws \InvalidArgumentException When the timeout is negative.
     */
    public function waitForExternalEvent(string $eventName, ?int $timeoutSeconds = null): mixed
    {
        return $this->executor->waitForEvent($eventName, $timeoutSeconds);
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
