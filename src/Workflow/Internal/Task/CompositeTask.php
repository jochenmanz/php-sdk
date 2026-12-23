<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Workflow\Task;
use Dapr\Workflow\TaskKind;

/**
 * A task that resolves from other tasks (whenAll, whenAny). It schedules nothing and takes no
 * sequence ID.
 *
 * The executor calls evaluate() after each history resolution inside the yielded tree. The
 * cursor is the history position reached so far: a child counts once it is resolved at or before
 * it, so a child that resolved earlier on its own is still ordered correctly against the rest.
 *
 * @internal
 */
abstract class CompositeTask extends Task
{
    /** @var array<array-key, Task> */
    private readonly array $children;

    /**
     * @param TaskKind|string $type A kind, or the string of one, as for `Task`
     * @param array<array-key, mixed> $tasks Child tasks, keyed as the caller keyed them
     * @throws \InvalidArgumentException When an element is not a Task or the same Task appears twice
     * @throws \ValueError When the string names no kind
     */
    public function __construct(TaskKind|string $type, array $tasks)
    {
        $kind = $type instanceof TaskKind ? $type : TaskKind::from($type);
        $type = $kind->value;
        $children = [];
        $seen = [];
        // @mago-expect analysis:mixed-assignment — the public array accepts runtime-invalid values so this loop can preserve its InvalidArgumentException; the value is narrowed immediately below.
        foreach ($tasks as $key => $task) {
            if (!$task instanceof Task) {
                throw new \InvalidArgumentException(sprintf(
                    '%s accepts only Task objects returned by the WorkflowContext; element %s is %s.',
                    $type,
                    var_export($key, true),
                    get_debug_type($task),
                ));
            }
            if (array_key_exists(spl_object_id($task), $seen)) {
                throw new \InvalidArgumentException(sprintf(
                    '%s was given the same Task twice (element %s).',
                    $type,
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
     * @return array<array-key, Task>
     */
    public function getChildren(): array
    {
        return $this->children;
    }

    /**
     * Resolve this task if its children, as of the history position $cursor, allow it.
     */
    abstract public function evaluate(int $cursor): void;

    /**
     * Evaluate nested composites, then return the children that are resolved at or before the cursor.
     *
     * @return array<array-key, Task>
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
    protected static function orderOf(Task $task): int
    {
        return $task->getResolution()->order ?? -1;
    }
}
