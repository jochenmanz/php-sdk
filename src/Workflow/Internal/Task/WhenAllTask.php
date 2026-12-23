<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

use Dapr\Workflow\TaskKind;

/**
 * Resolves to the children's results, keyed like the input array, once every child succeeded.
 * It fails fast: the earliest failure in history order fails it with that child's own exception.
 * Children that are still pending are left alone.
 *
 * @internal
 */
final class WhenAllTask extends CompositeTask
{
    /**
     * @param array<array-key, mixed> $tasks
     * @throws \InvalidArgumentException
     */
    public function __construct(array $tasks)
    {
        parent::__construct(TaskKind::WhenAll, $tasks);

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

        // The executor evaluates after every resolution, so the cursor lets in one child at a time
        // and the first failure that shows up is the earliest in history order.
        $resolved = $this->resolvedChildren($cursor);
        foreach ($resolved as $child) {
            $exception = $child->getException();
            if ($exception !== null) {
                $this->fail(
                    $child->getFailureType() ?? $exception::class,
                    $child->getFailureMessage() ?? $exception->getMessage(),
                    $exception,
                    $child->getResolution(),
                );
                return;
            }
        }

        if (count($resolved) === count($this->getChildren())) {
            $last = array_reduce($resolved, static fn(
                ?ResolvableTask $latest,
                ResolvableTask $child,
            ): ResolvableTask => $latest === null || self::orderOf($child) > self::orderOf($latest) ? $child : $latest);
            $this->complete(array_map(
                static fn(ResolvableTask $child): mixed => $child->getResult(),
                $resolved,
            ), $last?->getResolution());
        }
    }
}
