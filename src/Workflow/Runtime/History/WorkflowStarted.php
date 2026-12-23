<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\History;

/**
 * A turn of the orchestration begins. Its event's timestamp is the orchestration time of everything that follows,
 * until the next turn.
 *
 * @internal
 */
final readonly class WorkflowStarted implements HistoryEventData {}
