<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Workflow\TaskKind;

/**
 * Resolves to the child Task that resolved first in history order, whether it succeeded or failed.
 * It never throws a child's failure: the caller reads it with `$winner->getResult()`. The other
 * children stay pending and can be yielded later.
 *
 * @internal
 */
final class WhenAnyTask extends CompositeTask
{
    /**
     * @param array<array-key, mixed> $tasks
     * @throws \InvalidArgumentException When there is no task to wait for
     */
    public function __construct(array $tasks)
    {
        if ($tasks === []) {
            throw new \InvalidArgumentException('whenAny needs at least one task to wait for.');
        }

        parent::__construct(TaskKind::WhenAny, $tasks);
    }

    #[\Override]
    public function evaluate(int $cursor): void
    {
        if ($this->isCompleted()) {
            return;
        }

        // The earliest history position wins. Children that overlap (a task and a composite that wraps
        // it) resolve at the same position; the earliest of them in input array order wins that tie.
        $winner = null;
        foreach ($this->resolvedChildren($cursor) as $child) {
            if ($winner !== null && self::orderOf($child) >= self::orderOf($winner)) {
                continue;
            }
            $winner = $child;
        }

        if ($winner !== null) {
            $this->complete($winner, $winner->getResolution());
        }
    }
}
