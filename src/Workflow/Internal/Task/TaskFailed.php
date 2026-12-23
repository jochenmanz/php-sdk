<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Task;

/**
 * @internal
 */
final readonly class TaskFailed implements TaskOutcome
{
    public function __construct(
        public \Throwable $exception,
        public string $type,
        public string $message,
        public ?TaskResolution $at,
    ) {}

    #[\Override]
    public function resolution(): ?TaskResolution
    {
        return $this->at;
    }
}
