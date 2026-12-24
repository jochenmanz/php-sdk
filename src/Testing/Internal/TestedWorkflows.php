<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Workflow\WorkflowStatus;
use LogicException;

/**
 * The workflow instances of a test.
 *
 * @internal
 */
final class TestedWorkflows
{
    /** @var list<TestedWorkflow> every instance so far */
    public private(set) array $all = [];

    private int $executions = 0;

    public function __construct(
        private readonly TestClock $clock,
    ) {}

    /**
     * @param array{value: string}|null $input
     * @param array{seconds: int, nanos: int}|null $startAt
     */
    // @mago-expect lint:excessive-parameter-list — what the protocol says about a new instance
    public function start(
        string $name,
        ?array $input,
        ?string $instanceId = null,
        ?TestedWorkflow $parent = null,
        int $parentTaskId = 0,
        ?array $startAt = null,
        ?string $appId = null,
    ): TestedWorkflow {
        $id = $instanceId ?? $this->unusedId();
        if ($this->isActive($id, $appId)) {
            throw new LogicException("A workflow with the instance ID '{$id}' is running already.");
        }
        $workflow = new TestedWorkflow($id, $name, $this->nextExecutionId($id), $parent, $parentTaskId, $appId);
        $this->all[] = $workflow;
        $started = TestedWorkflow::started($name, $input, $this->startTime());
        if ($startAt !== null) {
            $this->clock->schedule(TestClock::fromTimestamp($startAt), $workflow, $started);

            return $workflow;
        }
        $workflow->inbox[] = $started;

        return $workflow;
    }

    /**
     * Continues a workflow as new.
     *
     * @param array{value: string}|null $input
     * @param list<array<string, mixed>> $carried events that the previous generation did not consume
     */
    public function restart(TestedWorkflow $workflow, ?array $input, array $carried): void
    {
        $workflow->restart($this->nextExecutionId($workflow->id), $this->startTime(), $input, $carried);
    }

    /**
     * @param array<string, mixed> $event
     */
    public function deliver(TestedWorkflow $workflow, array $event): void
    {
        // An event wakes a workflow whose start was scheduled for later.
        $start = $workflow->status === WorkflowStatus::Pending ? $this->clock->withdraw($workflow) : [];
        $workflow->inbox = [...$workflow->inbox, ...$start, $event];
        if (!array_key_exists('executionTerminated', $event)) {
            return;
        }
        foreach ($this->all as $child) {
            if ($child->parent() !== $workflow || $child->status->isTerminal()) {
                continue;
            }
            $this->deliver($child, $event);
        }
    }

    /**
     * Gives stalled workflows another chance.
     */
    public function wakeStalled(): void
    {
        foreach ($this->all as $workflow) {
            $workflow->isStalled = false;
        }
    }

    /** Every app has instance IDs of its own. */
    public function isActive(string $id, ?string $appId): bool
    {
        return array_any(
            $this->all,
            static fn(TestedWorkflow $workflow): bool => (
                $workflow->id === $id
                && $workflow->appId === $appId
                && !$workflow->status->isTerminal()
            ),
        );
    }

    private function unusedId(): string
    {
        $used = array_map(static fn(TestedWorkflow $workflow): string => $workflow->id, $this->all);
        $number = count($used) + 1;
        while (in_array("workflow-{$number}", $used, true)) {
            $number++;
        }

        return "workflow-{$number}";
    }

    /**
     * Another time for every start, because it tells the generations of a workflow apart. Time stands still in a test, so
     * each start is a microsecond later.
     *
     * @return array{seconds: int, nanos: int}
     */
    private function startTime(): array
    {
        return TestClock::toTimestamp($this->clock->now->modify('+' . ($this->executions - 1) . ' microseconds'));
    }

    private function nextExecutionId(string $id): string
    {
        $this->executions++;

        return "{$id}-{$this->executions}";
    }
}
