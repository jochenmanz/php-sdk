<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * @internal
 */
final readonly class TaskSucceeded
{
    public function __construct(
        public mixed $value,
        public ?TaskResolution $at,
    ) {}
}
