<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Internal;

use Closure;

/**
 * What happens to a task at one position of the history.
 *
 * @internal
 */
final readonly class Transition
{
    /**
     * @param int $order position of the history event, see {@see \Dapr\Workflow\Runtime\TaskResolution}
     * @param Closure(): void $apply
     */
    public function __construct(
        public int $order,
        public Closure $apply,
    ) {}
}
