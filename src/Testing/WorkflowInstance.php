<?php

declare(strict_types=1);

namespace Dapr\Testing;

use Closure;
use Dapr\Helpers\Internal\Hydrator;
use Dapr\Testing\Internal\TestedWorkflow;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Worker\FailureDetailsMapper;
use Dapr\Workflow\Internal\Worker\JsonPayload;
use Dapr\Workflow\WorkflowStatus;
use LogicException;

/**
 * A workflow instance in a {@see WorkflowTester}.
 */
// @mago-expect lint:too-many-methods — what a test can read from a workflow and do to it
final readonly class WorkflowInstance
{
    private const string STALLED = 'Deploy the version or the patch that it needs.';

    public string $id;

    public string $name;

    /**
     * @param Closure(array<string, mixed>): void $deliver hands an event to the workflow and lets it run
     * @param Closure(): bool $passTime moves on to the next timer
     *
     * @internal created by the tester
     */
    public function __construct(
        private TestedWorkflow $workflow,
        private Closure $deliver,
        private Closure $passTime,
    ) {
        $this->id = $workflow->id;
        $this->name = $workflow->name;
    }

    public function status(): WorkflowStatus
    {
        return $this->workflow->isStalled ? WorkflowStatus::Stalled : $this->workflow->status;
    }

    /**
     * @template T of object
     *
     * @param class-string<T>|'mixed'|'array'|'string'|'int'|'float'|'bool' $as class or built-in type to hydrate
     *
     * @return ($as is 'mixed' ? mixed : ($as is 'array' ? array<array-key, mixed>|null : ($as is 'string' ? string|null : ($as is 'int' ? int|null : ($as is 'float' ? float|null : ($as is 'bool' ? bool|null : T|null))))))
     *
     * @throws \InvalidArgumentException when the output does not fit `$as`
     * @throws LogicException when the workflow has not completed
     */
    public function output(string $as = 'mixed'): mixed
    {
        if ($this->workflow->status !== WorkflowStatus::Completed) {
            $reason = $this->failure()?->errorMessage;
            throw new LogicException(
                "Workflow '{$this->name}' has no output: it is {$this->status()->value}"
                . ($reason === null ? '' : " ({$reason})"),
            );
        }

        return Hydrator::hydrate($as, JsonPayload::decode($this->workflow->result));
    }

    /** Null unless the workflow failed. */
    public function failure(): ?FailureDetails
    {
        return $this->workflow->status === WorkflowStatus::Failed
            ? FailureDetailsMapper::fromMessage($this->workflow->failure)
            : null;
    }

    public function customStatus(): mixed
    {
        return JsonPayload::decode($this->workflow->customStatus);
    }

    /**
     * Raises an external event and runs the workflow until it waits again.
     *
     * @throws LogicException when the workflow has ended
     */
    public function raiseEvent(string $name, mixed $data = null): self
    {
        return $this->deliver('eventRaised', ['name' => $name, 'input' => self::payload($data)]);
    }

    public function suspend(): self
    {
        return $this->deliver('executionSuspended', []);
    }

    public function resume(): self
    {
        return $this->deliver('executionResumed', []);
    }

    /**
     * Ends the workflow and its child workflows.
     */
    public function terminate(): self
    {
        return $this->deliver('executionTerminated', []);
    }

    /**
     * Fires timers one after the other, without waiting, until the workflow has ended.
     *
     * @throws LogicException when it does not end, for example because it waits for an event
     */
    public function finish(): self
    {
        for ($timers = 0; !$this->workflow->status->isTerminal(); $timers++) {
            if ($this->workflow->isStalled) {
                throw new LogicException("Workflow '{$this->name}' is stalled. " . self::STALLED);
            }
            if ($timers === 5_000) {
                throw new LogicException(
                    "Workflow '{$this->name}' does not end. Use WorkflowTester::advance() instead.",
                );
            }
            if (!($this->passTime)()) {
                throw new LogicException(
                    "Workflow '{$this->name}' does not end: it is {$this->status()->value} and no timer is left. "
                    . 'Does it wait for an event?',
                );
            }
        }

        return $this;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function deliver(string $type, array $fields): self
    {
        if ($this->workflow->status->isTerminal()) {
            throw new LogicException("Workflow '{$this->name}' has ended: it is {$this->status()->value}");
        }
        if ($this->workflow->isStalled) {
            throw new LogicException(
                "Workflow '{$this->name}' is stalled, and Dapr rejects events for it. " . self::STALLED,
            );
        }
        ($this->deliver)(['eventId' => -1, $type => $fields]);

        return $this;
    }

    /**
     * @return array{value: string}|null
     */
    private static function payload(mixed $value): ?array
    {
        $json = JsonPayload::encode($value);

        return $json === null ? null : ['value' => $json];
    }
}
