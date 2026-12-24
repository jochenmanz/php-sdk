<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Workflow\Internal\Replay\WorkflowFiber;
use Dapr\Workflow\TaskKind;

/**
 * A task that resolves from other tasks (whenAll, whenAny). It schedules nothing and takes no
 * sequence ID.
 *
 * The executor calls evaluate() after each history resolution inside the awaited tree. The
 * cursor is the history position reached so far: a child counts once it is resolved at or before
 * it, so a child that resolved earlier on its own is still ordered correctly against the rest.
 *
 * @internal
 */
abstract class CompositeTask extends ResolvableTask
{
    /** @var array<array-key, ResolvableTask> */
    private readonly array $children;

    /**
     * @param array<array-key, mixed> $tasks Child tasks, keyed as the caller keyed them
     * @throws \InvalidArgumentException When an element is not a Task or the same Task appears twice
     */
    public function __construct(TaskKind $kind, array $tasks)
    {
        $children = [];
        $seen = [];
        // @mago-expect analysis:mixed-assignment — the public array accepts runtime-invalid values so this loop can preserve its InvalidArgumentException; the value is narrowed immediately below.
        foreach ($tasks as $key => $task) {
            if (!$task instanceof ResolvableTask) {
                throw new \InvalidArgumentException(sprintf(
                    '%s accepts only Task objects returned by the WorkflowContext; element %s is %s.',
                    $kind->value,
                    var_export($key, true),
                    get_debug_type($task),
                ));
            }
            if (array_key_exists(spl_object_id($task), $seen)) {
                throw new \InvalidArgumentException(sprintf(
                    '%s was given the same Task twice (element %s).',
                    $kind->value,
                    var_export($key, true),
                ));
            }
            $seen[spl_object_id($task)] = true;
            $children[$key] = $task;
        }

        parent::__construct(-1, $kind, '');
        $this->children = $children;
    }

    /**
     * @return array<array-key, ResolvableTask>
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    #[\Override]
    public function belongsTo(WorkflowFiber $fiber): bool
    {
        return (
            parent::belongsTo($fiber)
            && array_all($this->children, static fn(ResolvableTask $child): bool => $child->belongsTo($fiber))
        );
    }

    /**
     * Resolve this task if its children, as of the history position $cursor, allow it.
     */
    abstract public function evaluate(int $cursor): void;

    /**
     * Evaluate nested composites, then return the children that are resolved at or before the cursor.
     *
     * @return array<array-key, ResolvableTask>
     */
    protected function resolvedChildren(int $cursor): array
    {
        $resolved = [];
        foreach ($this->children as $key => $child) {
            if ($child instanceof self) {
                $child->evaluate($cursor);
            }
            if ($child->isCompleted() && self::orderOf($child) <= $cursor) {
                $resolved[$key] = $child;
            }
        }

        return $resolved;
    }

    /**
     * History position of a resolved task. A task that needed no history event (an empty whenAll)
     * counts as resolved before everything else.
     */
    protected static function orderOf(ResolvableTask $task): int
    {
        return $task->getResolution()->order ?? -1;
    }
}
