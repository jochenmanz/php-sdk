<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

final readonly class ScheduleChoice
{
    /**
     * @param 'step'|'abandon' $kind
     */
    private function __construct(
        public string $kind,
        public string $fiber,
    ) {}

    public static function step(string $fiber): self
    {
        return new self('step', $fiber);
    }

    public static function abandon(string $fiber): self
    {
        return new self('abandon', $fiber);
    }

    public function isAbandon(): bool
    {
        return $this->kind === 'abandon';
    }

    public function describe(): string
    {
        return "{$this->kind}({$this->fiber})";
    }
}
