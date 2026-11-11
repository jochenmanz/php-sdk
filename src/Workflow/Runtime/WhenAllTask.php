<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * Resolves to the children's results, keyed like the input array, once every child succeeded.
 * It fails fast: the earliest failure in history order fails it with that child's own exception.
 * Children that are still pending are left alone.
 */
final class WhenAllTask extends CompositeTask
{
    /**
     * @param array<array-key, mixed> $tasks
     * @throws \InvalidArgumentException
     */
    public function __construct(array $tasks)
    {
        parent::__construct('whenAll', $tasks);

        if ($tasks === []) {
            $this->complete([]);
        }
    }

    #[\Override]
    public function evaluate(int $cursor): void
    {
        if ($this->isCompleted()) {
            return;
        }

        $resolved = $this->resolvedChildren($cursor);
        $failed = null;
        $last = null;
        foreach ($resolved as $child) {
            if ($child->isFailed() && ($failed === null || self::orderOf($child) < self::orderOf($failed))) {
                $failed = $child;
            }
            if ($last === null || self::orderOf($child) > self::orderOf($last)) {
                $last = $child;
            }
        }

        if ($failed !== null) {
            $exception = $failed->getException();
            $this->fail(
                $failed->getFailureType() ?? $exception::class,
                $failed->getFailureMessage() ?? '',
                $exception,
                $failed->getResolution(),
            );
            return;
        }

        if (count($resolved) === count($this->getChildren())) {
            $this->complete(array_map(static fn(Task $child): mixed => $child->getResult(), $resolved), $last?->getResolution());
        }
    }
}
