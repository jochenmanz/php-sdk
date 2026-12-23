<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

/**
 * Events that arrive after this one wait until `ExecutionResumed`, except a termination.
 *
 * @internal
 */
final readonly class ExecutionSuspended implements HistoryEventData {}
