<?php

declare(strict_types=1);

namespace Dapr\Testing\Internal;

use Dapr\Workflow\WorkflowStatus;

/**
 * What a sidecar would store about one workflow instance.
 *
 * @internal
 */
final class TestedWorkflow
{
    public WorkflowStatus $status = WorkflowStatus::PENDING;

    /** Whether the deployed code lacks the version or a patch of this instance. It keeps the status it had before. */
    public bool $isStalled = false;

    /** @var list<array<string, mixed>> history events as messages */
    public array $history = [];

    /** @var list<array<string, mixed>> events that arrived but were not handled yet */
    public array $inbox = [];

    /** Continue-as-new starts another generation, for which the timers of the previous one mean nothing. */
    public int $generation = 0;

    public ?string $result = null;

    public ?string $customStatus = null;

    /** @var array<string, mixed>|null */
    public ?array $failure = null;

    /**
     * @param ?self $parent the workflow that waits for this one, at sequence ID `$parentTaskId`
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?self $parent = null,
        public readonly int $parentTaskId = 0,
    ) {}

    public function isReady(): bool
    {
        return $this->inbox !== [] && !$this->isStalled && !$this->status->isTerminal();
    }

    /** @return list<string> */
    public function patches(): array
    {
        $patches = [];
        foreach ($this->history as $event) {
            /** @var array{version?: array{patches: list<string>}} $turn */
            $turn = $event['workflowStarted'] ?? [];
            $patches = [...$patches, ...($turn['version']['patches'] ?? [])];
        }

        return $patches;
    }

    /**
     * @param array{value: string}|null $input
     */
    public function restart(?array $input): void
    {
        $this->generation++;
        $this->history = [];
        array_unshift($this->inbox, self::started($this->name, $input));
    }

    /**
     * @param array{value: string}|null $input
     *
     * @return array<string, mixed>
     */
    public static function started(string $name, ?array $input): array
    {
        return ['eventId' => -1, 'executionStarted' => ['name' => $name, 'input' => $input]];
    }
}
