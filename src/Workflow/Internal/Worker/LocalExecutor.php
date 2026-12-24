<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Closure;
use Dapr\Concurrency\Internal\SwooleHooks;
use Dapr\Exceptions\TaskCancelled;
use Dapr\Grpc\Internal\Channel;
use Dapr\Grpc\Internal\Codec;
use Dapr\Tracing\Internal\CurrentTrace;
use Dapr\Tracing\Internal\RecordedSpan;
use Dapr\Workflow\ActivityContext;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Registry;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Executes registered workflows and activities in-process.
 *
 * Exceptions thrown by user code are encoded into the failure result. {@see TaskCancelled} propagates so the sidecar
 * redelivers the work item.
 *
 * @internal
 */
final readonly class LocalExecutor implements WorkItemExecutor, RemembersHistory
{
    private Codec $codec;

    private RegisteredHandlers $handlers;

    private WorkflowTurn $turn;

    public function __construct(
        Registry $registry,
        private LoggerInterface $logger,
        private ?HistoryCache $histories = null,
    ) {
        $this->codec = new Codec();
        $this->handlers = $registry->handlers();
        $this->turn = new WorkflowTurn($this->handlers, $logger);
    }

    #[\Override]
    public function connectedTo(Channel $channel): self
    {
        return clone($this, ['histories' => new HistoryCache($channel)]);
    }

    #[\Override]
    public function execute(string $workItem, ?Closure $isWanted = null): ?WorkItemResult
    {
        $item = WorkItemAddress::decode($this->codec, $workItem);
        $address = WorkItemAddress::from($item);
        if ($address === null) {
            return null;
        }
        if (array_key_exists('workflowRequest', $item)) {
            SwooleHooks::refuseAll(); // here, because an error inside of the turn would fail the workflow
            $request = $item['workflowRequest'];

            $past = $this->histories?->complete($request) ?? PastEvents::of($request['pastEvents']);
            $result = $this->turn->run($address, $request, $past);
            if ($result->endsRun) {
                $this->histories?->forget($request['instanceId']);
            }

            return $result;
        }
        if (array_key_exists('activityRequest', $item)) {
            $request = $item['activityRequest'];
            $instanceId = $request['workflowInstance']['instanceId'] ?? '';

            return $this->result(
                $address,
                "Activity {$request['name']} of workflow {$instanceId}",
                fn(): array => RecordedSpan::during(
                    CurrentTrace::of(
                        $request['parentTraceContext']['traceParent'] ?? null,
                        $request['parentTraceContext']['traceState']['value'] ?? null,
                    ),
                    static fn(): array => ["activity {$request['name']}", ['dapr.workflow.instance_id' => $instanceId]],
                    fn(): array => $this->activity(new ActivityContext(
                        activityName: $request['name'],
                        instanceId: $instanceId,
                        taskId: $request['taskId'],
                        input: JsonPayload::decode($request['input']['value'] ?? null),
                        taskExecutionId: $request['taskExecutionId'],
                        propagatedHistory: PropagatedHistories::fromMessage($request['propagatedHistory'] ?? null),
                    )),
                ),
            );
        }

        return null; // health ping or unrecognized work-item kind
    }

    /**
     * @param Closure(): array<string, mixed> $work returns the remaining payload fields
     */
    private function result(WorkItemAddress $address, string $title, Closure $work): WorkItemResult
    {
        try {
            return new WorkItemResult($address->kind, $this->codec->encode($address->kind->message(), [
                ...$address->fields,
                ...$work(),
            ]));
        } catch (TaskCancelled $cancelled) {
            throw $cancelled;
        } catch (Throwable $failure) {
            $this->logger->error('{work} failed: {message}', [
                'work' => $title,
                'message' => $failure->getMessage(),
                'exception' => $failure,
            ]);

            return $address->failed(FailureDetails::fromThrowable($failure));
        }
    }

    /**
     * @return array<string, mixed> the outcome's fields of `ActivityResponse`
     */
    private function activity(ActivityContext $context): array
    {
        $activity = $this->handlers->activity($context->getActivityName());
        $result = JsonPayload::encode($activity($context, $context->getInput()));

        return ['result' => $result === null ? null : ['value' => $result]];
    }
}
