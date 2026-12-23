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

    /**
     * Event names match case-insensitively, matching the sidecar's rule for cancelling a wait's timeout.
     */
    public static function key(string $name): string
    {
        return mb_strtolower($name, 'UTF-8');
    }
}
