<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\History;

/**
 * @internal
 */
final readonly class EventRaised implements HistoryEventData
{
    public function __construct(
        public string $name,
        public mixed $data = null,
    ) {}
}
