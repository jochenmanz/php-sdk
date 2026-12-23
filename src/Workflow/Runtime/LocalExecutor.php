<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Runtime\Action\FailOrchestration;
use Dapr\Workflow\Runtime\History\ExecutionStarted;
use Dapr\Workflow\Runtime\History\HistoryEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the registered workflows and activities in this process.
 *
 * An exception they throw is part of the answer: it fails the activity or the workflow. Only a cancellation passes, and
 * the sidecar then hands the item out again.
 *
 * @internal
 */
final readonly class LocalExecutor implements WorkItemExecutor
{
    private Codec $codec;

    public function __construct(
        private Registry $registry,
        private LoggerInterface $logger,
    ) {
        $this->codec = new Codec();
    }

    #[\Override]
    public function execute(string $workItem): ?WorkItemResult
    {
        /**
         * @var array{
         *     workflowRequest?: array{
         *         instanceId: string,
         *         executionId?: array{value: string},
         *         pastEvents: list<array<string, mixed>>,
         *         newEvents: list<array<string, mixed>>,
         *     },
         *     activityRequest?: array{
         *         name: string,
         *         input?: array{value: string},
         *         workflowInstance?: array{instanceId: string},
         *         taskId: int,
         *         taskExecutionId: string,
         *     },
         *     completionToken: string,
         * } $item
         */
        $item = $this->codec->decode('WorkItem', $workItem);
        if (array_key_exists('workflowRequest', $item)) {
            $request = $item['workflowRequest'];
            $outcome = $this->turn(
                $request['instanceId'],
                $request['executionId']['value'] ?? '',
                $request['pastEvents'],
                $request['newEvents'],
            );

            return new WorkItemResult(WorkItemKind::Workflow, $this->codec->encode('WorkflowResponse', [
                'instanceId' => $request['instanceId'],
                'completionToken' => $item['completionToken'],
                ...$outcome,
            ]));
        }
        if (array_key_exists('activityRequest', $item)) {
            $request = $item['activityRequest'];
            $context = new ActivityContext(
                activityName: $request['name'],
                instanceId: $request['workflowInstance']['instanceId'] ?? '',
                taskId: $request['taskId'],
                input: JsonPayload::decode($request['input']['value'] ?? null),
                taskExecutionId: $request['taskExecutionId'],
            );

            return new WorkItemResult(WorkItemKind::Activity, $this->codec->encode('ActivityResponse', [
                'instanceId' => $context->getInstanceId(),
                'taskId' => $context->getTaskId(),
                'completionToken' => $item['completionToken'],
                ...$this->activity($context),
            ]));
        }

        return null; // a health ping, or a kind of work this SDK did not ask for
    }

    /**
     * @param list<array<string, mixed>> $pastEvents
     * @param list<array<string, mixed>> $newEvents
     *
     * @return array<string, mixed> the outcome's fields of `WorkflowResponse`
     */
    private function turn(string $instanceId, string $executionId, array $pastEvents, array $newEvents): array
    {
        try {
            $past = array_map(HistoryEventMapper::map(...), $pastEvents);
            $new = array_map(HistoryEventMapper::map(...), $newEvents);
            $started = array_find(
                [...$past, ...$new],
                static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted,
            )?->data;
            $name = $started instanceof ExecutionStarted ? $started->name : '';
            $result = new OrchestrationExecutor($instanceId, $executionId)->execute(
                $this->registry->getWorkflow($name),
                $started instanceof ExecutionStarted ? $started->input : null,
                $past,
                $new,
            );

            return self::outcome($result);
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Workflow {instance} failed: {message}', [
                'instance' => $instanceId,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return self::outcome(new OrchestrationResult([
                0 => new FailOrchestration(FailureDetails::fromThrowable($failure)),
            ]));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function outcome(OrchestrationResult $result): array
    {
        $actions = [];
        foreach ($result->actions as $id => $action) {
            $actions[] = WorkflowActionMapper::map($id, $action);
        }
        $status = JsonPayload::encode($result->customStatus);

        return ['actions' => $actions, 'customStatus' => $status === null ? null : ['value' => $status]];
    }

    /**
     * @return array<string, mixed> the outcome's fields of `ActivityResponse`
     */
    private function activity(ActivityContext $context): array
    {
        try {
            $activity = $this->registry->getActivity($context->getActivityName());
            $result = JsonPayload::encode($activity($context, $context->getInput()));

            return ['result' => $result === null ? null : ['value' => $result]];
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('Activity {activity} of workflow {instance} failed: {message}', [
                'activity' => $context->getActivityName(),
                'instance' => $context->getInstanceId(),
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return ['failureDetails' => FailureDetailsMapper::toMessage(FailureDetails::fromThrowable($failure))];
        }
    }
}
