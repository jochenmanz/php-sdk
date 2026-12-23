<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Action;

/**
 * A timer that fires at once, so that the workflow continues as new in the next turn.
 *
 * Dapr drops the workflows that a turn starts if the same turn continues as new, so the starts have to be saved first.
 *
 * @internal
 */
final readonly class PostponeContinueAsNew implements OrchestrationAction
{
    /** Name of the timer, which tells it apart from the timers of the workflow. */
    public const string NAME = 'continue-as-new';

    public function __construct(
        public \DateTimeImmutable $fireAt,
    ) {}
}
