<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Throwable;

final readonly class StepResult
{
    /**
     * @param 'suspended'|'returned'|'threw'|'abandoned' $status
     */
    public function __construct(
        public string $fiber,
        public string $status,
        public ?SuspensionPoint $suspension,
        public mixed $returnValue,
        public ?Throwable $thrown,
    ) {}

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    public function returned(): bool
    {
        return $this->status === 'returned';
    }

    public function threw(?string $class = null): bool
    {
        if ($this->status !== 'threw' || $this->thrown === null) {
            return false;
        }

        return $class === null || $this->thrown instanceof $class;
    }
}
