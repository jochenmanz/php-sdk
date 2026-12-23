<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

final readonly class ScheduleReport
{
    /**
     * @param list<ScheduleFailure> $failures
     */
    public function __construct(
        public int $schedulesExplored,
        public bool $truncated,
        public array $failures,
    ) {}

    public function passed(): bool
    {
        return $this->failures === [];
    }

    public function firstFailure(): ?ScheduleFailure
    {
        return $this->failures[0] ?? null;
    }
}
