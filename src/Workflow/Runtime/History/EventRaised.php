<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

final readonly class EventRaised implements HistoryEventData
{
    public function __construct(
        public string $name,
        public mixed $data = null,
    ) {}
}
