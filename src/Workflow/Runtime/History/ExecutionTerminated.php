<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

/**
 * @internal
 */
final readonly class ExecutionTerminated implements HistoryEventData
{
    public function __construct(
        public mixed $output,
    ) {}
}
