<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * @internal
 */
final readonly class TaskSucceeded implements TaskOutcome
{
    public function __construct(
        public mixed $value,
        public ?TaskResolution $at,
    ) {}

    #[\Override]
    public function resolution(): ?TaskResolution
    {
        return $this->at;
    }
}
