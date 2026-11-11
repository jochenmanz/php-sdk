<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Resolves to the child Task that resolved first in history order, whether it succeeded or failed.
 * It never throws a child's failure: the caller reads it with `$winner->getResult()`. The other
 * children stay pending and can be yielded later.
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

        parent::__construct('whenAny', $tasks);
    }

    #[\Override]
    public function evaluate(int $cursor): void
    {
        if ($this->isCompleted()) {
            return;
        }

        $winner = null;
        foreach ($this->resolvedChildren($cursor) as $child) {
            if ($winner === null || self::orderOf($child) < self::orderOf($winner)) {
                $winner = $child;
            }
        }

        if ($winner !== null) {
            $this->complete($winner, $winner->getResolution());
        }
    }
}
