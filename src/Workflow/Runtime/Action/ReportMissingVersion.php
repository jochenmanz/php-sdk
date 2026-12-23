<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime\Action;

/**
 * This worker lacks the version that the instance started with: the instance waits, stalled, for a worker that has it.
 *
 * @internal
 */
final readonly class ReportMissingVersion implements OrchestrationAction {}
