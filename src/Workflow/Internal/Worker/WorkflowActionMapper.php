<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Workflow\HistoryPropagation;
use Dapr\Workflow\Internal\Action\CompleteOrchestration;
use Dapr\Workflow\Internal\Action\ContinueAsNew;
use Dapr\Workflow\Internal\Action\CreateActivityRetryTimer;
use Dapr\Workflow\Internal\Action\CreateChildWorkflow;
use Dapr\Workflow\Internal\Action\CreateChildWorkflowRetryTimer;
use Dapr\Workflow\Internal\Action\CreateEventTimeout;
use Dapr\Workflow\Internal\Action\CreateTimer;
use Dapr\Workflow\Internal\Action\FailOrchestration;
use Dapr\Workflow\Internal\Action\OrchestrationAction;
use Dapr\Workflow\Internal\Action\PostponeContinueAsNew;
use Dapr\Workflow\Internal\Action\ReportMissingVersion;
use Dapr\Workflow\Internal\Action\ScheduleTask;
use Dapr\Workflow\Internal\Action\StartIndependentWorkflow;
use Dapr\Workflow\Internal\Action\TerminateOrchestration;
use Dapr\Workflow\Internal\History\EventRaised;
use Dapr\Workflow\Internal\History\HistoryEvent;

/**
 * Serializes an `OrchestrationAction` into the `WorkflowAction` message sent to the sidecar.
 *
 * @internal
 */
final class WorkflowActionMapper
{
    /** `OrchestrationStatus` in the proto. */
    public const int COMPLETED = 1;
    public const int CONTINUED_AS_NEW = 2;
    public const int FAILED = 3;
    public const int TERMINATED = 5;

    /** `HistoryPropagationScope` in the proto. */
    public const int OWN_HISTORY = 1;
    public const int LINEAGE = 2;

    private function __construct() {}

    /**
     * @param int $id Sequence ID of the action (its key in `OrchestrationResult::$actions`)
     *
     * @return array<string, mixed>
     *
     * @throws \LogicException when the action variant is unsupported
     */
    public static function map(int $id, OrchestrationAction $action): array
    {
        $appId = match (true) {
            $action instanceof ScheduleTask,
            $action instanceof CreateChildWorkflow,
            $action instanceof StartIndependentWorkflow,
                => $action->appId,
            default => null,
        };

        return [
            'id' => $id,
            'router' => $appId === null ? null : ['targetAppID' => $appId],
            ...match (true) {
                $action instanceof ScheduleTask => ['scheduleTask' => [
                    'name' => $action->name,
                    'input' => self::payload($action->input),
                    'taskExecutionId' => $action->taskExecutionId,
                    'historyPropagationScope' => self::scope($action->propagation),
                ]],
                $action instanceof CreateChildWorkflow => ['createChildWorkflow' => [
                    'instanceId' => $action->instanceId,
                    'name' => $action->name,
                    'input' => self::payload($action->input),
                    'retryParentInstanceInfo' => $action->retryParentInstanceId === null
                        ? null
                        : ['instanceID' => $action->retryParentInstanceId],
                    'historyPropagationScope' => self::scope($action->propagation),
                ]],
                $action instanceof StartIndependentWorkflow => ['createDetachedWorkflow' => [
                    'instanceId' => $action->instanceId,
                    'name' => $action->name,
                    'input' => self::payload($action->input),
                    'scheduledStartTimestamp' => $action->startAt === null
                        ? null
                        : self::timestamp($action->startAt, 'u', 1000),
                ]],
                $action instanceof CreateTimer,
                $action instanceof CreateEventTimeout,
                $action instanceof CreateActivityRetryTimer,
                $action instanceof CreateChildWorkflowRetryTimer,
                $action instanceof PostponeContinueAsNew,
                    => ['createTimer' => self::timer($action)],
                $action instanceof ReportMissingVersion => ['workflowVersionNotAvailable' => []],
                default => ['completeWorkflow' => self::completion($action)],
            },
        ];
    }

    private static function scope(?HistoryPropagation $propagation): ?int
    {
        return match ($propagation) {
            HistoryPropagation::OwnHistory => self::OWN_HISTORY,
            HistoryPropagation::Lineage => self::LINEAGE,
            null => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function timer(CreateTimer|CreateEventTimeout|CreateActivityRetryTimer|CreateChildWorkflowRetryTimer|PostponeContinueAsNew $action): array
    {
        return [
            // In milliseconds, the precision the executor computes deadlines with
            'fireAt' => self::timestamp($action->fireAt, 'v', 1_000_000),
            ...match (true) {
                $action instanceof CreateTimer => ['createTimer' => []],
                $action instanceof PostponeContinueAsNew => ['name' => $action::NAME, 'createTimer' => []],
                $action instanceof CreateEventTimeout => ['externalEvent' => ['name' => $action->eventName]],
                $action instanceof CreateActivityRetryTimer => [
                    'name' => $action->name,
                    'activityRetry' => ['taskExecutionId' => $action->taskExecutionId],
                ],
                $action instanceof CreateChildWorkflowRetryTimer => [
                    'name' => $action->name,
                    'childWorkflowRetry' => ['instanceId' => $action->instanceId],
                ],
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function completion(OrchestrationAction $action): array
    {
        return match (true) {
            $action instanceof CompleteOrchestration => self::ended(self::COMPLETED, $action->result),
            $action instanceof TerminateOrchestration => self::ended(self::TERMINATED, $action->output),
            $action instanceof ContinueAsNew => [
                ...self::ended(self::CONTINUED_AS_NEW, $action->newInput),
                'carryoverEvents' => array_map(self::raisedEvent(...), $action->carriedEvents),
            ],
            $action instanceof FailOrchestration => [
                'workflowStatus' => self::FAILED,
                'failureDetails' => FailureDetailsMapper::toMessage($action->failure),
            ],
            default => throw new \LogicException('No message for ' . $action::class),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function raisedEvent(HistoryEvent $event): array
    {
        return [
            'eventId' => -1,
            'timestamp' => $event->timestamp === null ? null : self::timestamp($event->timestamp, 'u', 1000),
            'eventRaised' => $event->data instanceof EventRaised
                ? ['name' => $event->data->name, 'input' => self::payload($event->data->data)]
                : throw new \LogicException('Only raised events are carried over'),
        ];
    }

    /**
     * @param string $fraction DateTime format specifier for the fractional second, and nanoseconds per unit
     *
     * @return array{seconds: int, nanos: int}
     */
    private static function timestamp(\DateTimeImmutable $time, string $fraction, int $nanos): array
    {
        return ['seconds' => $time->getTimestamp(), 'nanos' => (int) $time->format($fraction) * $nanos];
    }

    /**
     * @return array<string, mixed>
     */
    private static function ended(int $status, mixed $result): array
    {
        return ['workflowStatus' => $status, 'result' => self::payload($result)];
    }

    /**
     * @return array{value: string}|null
     */
    private static function payload(mixed $value): ?array
    {
        $json = JsonPayload::encode($value);

        return $json === null ? null : ['value' => $json];
    }
}
