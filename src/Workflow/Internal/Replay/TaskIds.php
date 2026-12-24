<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Replay;

use Dapr\Workflow\Internal\History\IndependentWorkflowStarted;
use Dapr\Workflow\Internal\History\TaskScheduled;

/**
 * Derives the IDs that a workflow gives to what it starts. They have to be the same on every replay.
 *
 * Continue-as-new resets sequence IDs under the same instance ID, so the generation is a part of every ID.
 *
 * @internal
 */
final readonly class TaskIds
{
    /**
     * @param string $generation what tells this continue-as-new generation from the others, see
     *     {@see RecordedHistory::generation()}; empty when nothing does
     */
    public function __construct(
        private RecordedHistory $history,
        private string $instanceId,
        private string $generation,
    ) {}

    /**
     * Derive the task execution ID for the activity call whose first attempt owns `$firstAttemptTaskId`.
     *
     * Because the ID identifies the logical call, every retry attempt passes the first attempt's sequence
     * ID, never its own. A value recorded by the sidecar on that attempt's `taskScheduled` event takes
     * precedence (matching durabletask-go).
     */
    public function taskExecutionId(int $firstAttemptTaskId): string
    {
        $recorded = $this->history->scheduled[$firstAttemptTaskId]['event'] ?? null;
        if ($recorded instanceof TaskScheduled && $recorded->taskExecutionId !== '') {
            return $recorded->taskExecutionId;
        }

        $bytes = substr(
            hash(
                'sha256',
                implode("\0", ['task-execution-id', $this->instanceId, $this->generation, $firstAttemptTaskId]),
                binary: true,
            ),
            0,
            16,
        );
        // UUIDv8 (RFC 9562): custom data with the version and variant bits set.
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x80);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @param ?string $explicit the ID that the workflow chose itself, if it did
     */
    public function childWorkflow(int $taskId, ?string $explicit): string
    {
        return $explicit ?? 'child-' . $this->instanceHash($taskId);
    }

    /**
     * When history already started the workflow, the recorded ID counts: after a rerun, this instance has another ID
     * than the one that the new ID would be derived from.
     *
     * @param ?string $explicit the ID that the workflow chose itself, if it did
     */
    public function independentWorkflow(int $taskId, ?string $explicit): string
    {
        $recorded = $this->history->scheduled[$taskId]['event'] ?? null;

        return $recorded instanceof IndependentWorkflowStarted
            ? $recorded->instanceId
            : $explicit ?? 'independent-' . $this->instanceHash($taskId);
    }

    /**
     * The ID for the `$number`th call of `getRandomId()` in this generation.
     */
    public function random(string $purpose, int $number): string
    {
        return hash('sha256', implode("\0", ['random-id', $this->instanceId, $this->generation, $purpose, $number]));
    }

    private function instanceHash(int $taskId): string
    {
        $seed = $this->generation === ''
            ? "{$this->instanceId}-{$taskId}"
            : implode("\0", [$this->instanceId, $this->generation, $taskId]);

        return substr(hash('sha256', $seed), 0, 32);
    }
}
