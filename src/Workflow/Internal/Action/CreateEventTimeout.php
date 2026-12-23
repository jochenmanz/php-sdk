<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * The timer that bounds a wait for an external event.
 *
 * @internal
 */
final readonly class CreateEventTimeout implements OrchestrationAction
{
    public function __construct(
        public \DateTimeImmutable $fireAt,
        public string $eventName,
    ) {}
}
