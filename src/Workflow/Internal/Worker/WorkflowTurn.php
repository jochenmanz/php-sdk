<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\ReportMissingVersion;
use Dapr\Workflow\Internal\History\ExecutionStarted;
use Dapr\Workflow\Internal\History\HistoryEvent;
use Dapr\Workflow\Internal\History\HistoryEventMapper;
use Dapr\Workflow\Internal\Replay\OrchestrationExecutor;
use Dapr\Workflow\Internal\Replay\OrchestrationResult;
use Dapr\Workflow\Internal\Replay\RecordedHistory;
use Dapr\Workflow\NotRegisteredException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one turn of a workflow with the version of the code that the instance started with.
 *
 * @phpstan-import-type PropagatedChunk from PropagatedHistories
 *
 * @internal
 */
final readonly class WorkflowTurn
{
    public function __construct(
        private RegisteredHandlers $handlers,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array{
     *     instanceId: string,
     *     executionId?: array{value: string},
     *     pastEvents: list<array<string, mixed>>,
     *     newEvents: list<array<string, mixed>>,
     *     propagatedHistory?: array{chunks: list<PropagatedChunk>},
     *     ...
     * } $request
     * @param PastEvents $history all events before this turn, of which the request may hold only the last ones
     */
    public function run(WorkItemAddress $address, array $request, PastEvents $history): WorkItemResult
    {
        $title = "Workflow {$request['instanceId']}";
        $past = $history->events;
        $new = array_map(HistoryEventMapper::map(...), $request['newEvents']);
        $started = array_find(
            [...$past, ...$new],
            static fn(HistoryEvent $event): bool => $event->data instanceof ExecutionStarted,
        )?->data;
        $name = $started instanceof ExecutionStarted ? $started->name : '';

        $recorded = $history->version();
        $executor = null;
        try {
            $version = RecordedHistory::hasStarted($past) ? $recorded->name : $this->handlers->currentVersion($name);
            $workflow = $this->handlers->workflow($name, $version);
            $executor = new OrchestrationExecutor(
                $request['instanceId'],
                $request['executionId']['value'] ?? '',
                $version,
                $request['propagatedHistory'] ?? null,
            );
            $result = $executor->execute(
                $workflow,
                $started instanceof ExecutionStarted ? $started->input : null,
                $past,
                $new,
            );

            return $this->answer($address, $result, $executor->version());
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (NotRegisteredException|VersionNotAvailable $missing) {
            if ($missing instanceof NotRegisteredException && $recorded->patches === []) {
                $this->logger->error('{work} failed: {message}', [
                    'work' => $title,
                    'message' => $missing->getMessage(),
                ]);

                return $this->failure($address, $executor, $missing, $recorded);
            }
            $this->logger->warning('{work} waits for a worker with its version: {message}', [
                'work' => $title,
                'message' => $missing->getMessage(),
            ]);

            return $this->answer($address, new OrchestrationResult([new ReportMissingVersion()]), $recorded);
        } catch (Throwable $failure) {
            $this->logger->error('{work} failed: {message}', [
                'work' => $title,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return $this->failure($address, $executor, $failure, $recorded);
        }
    }

    private function failure(
        WorkItemAddress $address,
        ?OrchestrationExecutor $executor,
        Throwable $failure,
        WorkflowVersion $recorded,
    ): WorkItemResult {
        try {
            if ($executor !== null) {
                return $this->answer($address, $executor->failed($failure), $executor->version());
            }
        } catch (Throwable) { // @mago-expect lint:no-empty-catch-clause — an input that JSON cannot represent; see below
        }

        return $address->failed(FailureDetails::fromThrowable($failure), $executor?->version() ?? $recorded);
    }

    private function answer(
        WorkItemAddress $address,
        OrchestrationResult $result,
        WorkflowVersion $version,
    ): WorkItemResult {
        $actions = [];
        foreach ($result->actions as $id => $action) {
            $actions[] = WorkflowActionMapper::map($id, $action);
        }
        $status = JsonPayload::encode($result->customStatus);

        return new WorkItemResult($address->kind, new Codec()->encode($address->kind->message(), [
            ...$address->fields,
            'actions' => $actions,
            'customStatus' => $status === null ? null : ['value' => $status],
            ...$version->toMessage(),
        ]), endsRun: array_any($actions, static fn(array $action): bool => array_key_exists('completeWorkflow', $action)));
    }
}
