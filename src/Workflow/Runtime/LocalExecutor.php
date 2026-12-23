<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Closure;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Codec;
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
    public function execute(string $workItem, ?Closure $isWanted = null): ?WorkItemResult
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

            return $this->result(
                WorkItemKind::Workflow,
                ['instanceId' => $request['instanceId'], 'completionToken' => $item['completionToken']],
                "Workflow {$request['instanceId']}",
                fn(): array => $this->turn(
                    $request['instanceId'],
                    $request['executionId']['value'] ?? '',
                    $request['pastEvents'],
                    $request['newEvents'],
                ),
            );
        }
        if (array_key_exists('activityRequest', $item)) {
            $request = $item['activityRequest'];
            $instanceId = $request['workflowInstance']['instanceId'] ?? '';

            return $this->result(
                WorkItemKind::Activity,
                [
                    'instanceId' => $instanceId,
                    'taskId' => $request['taskId'],
                    'completionToken' => $item['completionToken'],
                ],
                "Activity {$request['name']} of workflow {$instanceId}",
                fn(): array => $this->activity(new ActivityContext(
                    activityName: $request['name'],
                    instanceId: $instanceId,
                    taskId: $request['taskId'],
                    input: JsonPayload::decode($request['input']['value'] ?? null),
                    taskExecutionId: $request['taskExecutionId'],
                )),
            );
        }

        return null; // a health ping, or a kind of work this SDK did not ask for
    }

    /**
     * @param array<string, mixed> $address the fields that say which work item the answer is for
     * @param Closure(): array<string, mixed> $work returns the other fields
     */
    private function result(WorkItemKind $kind, array $address, string $title, Closure $work): WorkItemResult
    {
        try {
            return new WorkItemResult($kind, $this->codec->encode($kind->message(), [...$address, ...$work()]));
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('{work} failed: {message}', [
                'work' => $title,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return WorkItemResult::failed($kind, $address, FailureDetails::fromThrowable($failure));
        }
    }

    /**
     * @param list<array<string, mixed>> $pastEvents
     * @param list<array<string, mixed>> $newEvents
     *
     * @return array<string, mixed> the outcome's fields of `WorkflowResponse`
     */
    private function turn(string $instanceId, string $executionId, array $pastEvents, array $newEvents): array
    {
        $past = array_map(HistoryEventMapper::map(...), $pastEvents);
        $new = array_map(HistoryEventMapper::map(...), $newEvents);
        $started = array_find(
            [...$past, ...$new],
            static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted,
        )?->data;
        $isStarted = $started instanceof ExecutionStarted;
        $result = new OrchestrationExecutor($instanceId, $executionId)->execute(
            $this->registry->getWorkflow($isStarted ? $started->name : ''),
            $isStarted ? $started->input : null,
            $past,
            $new,
        );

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
        $activity = $this->registry->getActivity($context->getActivityName());
        $result = JsonPayload::encode($activity($context, $context->getInput()));

        return ['result' => $result === null ? null : ['value' => $result]];
    }
}
