<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\DaprThrowable;

/**
 * Thrown when replay allocates a sequence ID to a different kind of task (or a different
 * activity or child-workflow name) than the history recorded for that ID. The orchestrator
 * code has changed incompatibly since the instance started, so continuing would resolve
 * tasks against the wrong history events.
 *
 * It is a LogicException, not a RuntimeException, so an orchestrator's
 * `catch (\RuntimeException)` around a failed task does not swallow it.
 */
final class NonDeterministicWorkflowException extends \LogicException implements DaprThrowable
{
    /**
     * @internal
     *
     * @param string  $recordedKind  Kind in history: 'activity', 'childWorkflow' or 'timer'
     * @param ?string $recordedName  Activity or child-workflow name in history, if recorded
     * @param string  $producedKind  Kind the orchestrator code produced for the same ID
     * @param ?string $producedName  Activity or child-workflow name the code produced
     */
    public function __construct(
        /** @internal */
        public readonly int $sequenceId,
        /** @internal */
        public readonly string $recordedKind,
        /** @internal */
        public readonly ?string $recordedName,
        /** @internal */
        public readonly string $producedKind,
        /** @internal */
        public readonly ?string $producedName,
    ) {
        parent::__construct(sprintf(
            'Non-deterministic workflow: sequence ID %d was recorded in history as %s, '
            . 'but the orchestrator code now produces %s for it.',
            $sequenceId,
            self::describe($recordedKind, $recordedName),
            self::describe($producedKind, $producedName),
        ));
    }

    private static function describe(string $kind, ?string $name): string
    {
        $label = $kind === 'childWorkflow' ? 'child workflow' : $kind;

        return $name === null ? $label : "{$label} '{$name}'";
    }
}
