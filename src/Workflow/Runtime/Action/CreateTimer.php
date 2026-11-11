<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

final readonly class CreateTimer implements OrchestrationAction
{
    public function __construct(
        public \DateTimeImmutable $fireAt,
    ) {}
}
