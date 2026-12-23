<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Throwable;

final readonly class ScheduleFailure
{
    /**
     * @param list<ScheduleChoice> $choices
     * @param list<string>         $trace
     */
    public function __construct(
        public array $choices,
        public array $trace,
        public Throwable $error,
    ) {}

    public function describe(): string
    {
        $path = implode(' -> ', array_map(static fn(ScheduleChoice $c): string => $c->describe(), $this->choices));

        return "Schedule [{$path}] failed: {$this->error->getMessage()}\nTrace:\n" . implode("\n", $this->trace);
    }
}
