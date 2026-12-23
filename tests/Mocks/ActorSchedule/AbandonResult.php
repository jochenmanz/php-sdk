<?php

declare(strict_types=1);

namespace Dapr\Tests\Mocks\ActorSchedule;

use Throwable;

final readonly class AbandonResult
{
    public function __construct(
        public string $fiber,
        public ?SuspensionPoint $suspendedAt,
        public bool $unwound,
        public ?Throwable $unwindError,
    ) {}
}
