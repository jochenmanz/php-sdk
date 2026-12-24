<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\DaprException;
use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\FailureDetails;

/**
 * Identifies the work item to which a completion belongs.
 *
 * @phpstan-import-type PropagatedChunk from PropagatedHistories
 * @phpstan-type Item array{
 *     workflowRequest?: array{
 *         instanceId: string,
 *         executionId?: array{value: string},
 *         pastEvents: list<array<string, mixed>>,
 *         cachedHistory?: array{eventCount: int},
 *         newEvents: list<array<string, mixed>>,
 *         propagatedHistory?: array{chunks: list<PropagatedChunk>},
 *     },
 *     activityRequest?: array{
 *         name: string,
 *         input?: array{value: string},
 *         workflowInstance?: array{instanceId: string},
 *         taskId: int,
 *         taskExecutionId: string,
 *         parentTraceContext?: array{traceParent: string, traceState?: array{value: string}},
 *         propagatedHistory?: array{chunks: list<PropagatedChunk>},
 *     },
 *     completionToken: string,
 * }
 * @internal
 */
final readonly class WorkItemAddress
{
    /** @param array{instanceId: string, completionToken: string, taskId?: int} $fields */
    private function __construct(
        public WorkItemKind $kind,
        public array $fields,
        private WorkflowVersion $recorded = new WorkflowVersion(),
    ) {}

    /** @return Item */
    public static function decode(Codec $codec, string $workItem): array
    {
        /** @var Item */
        return $codec->decode('WorkItem', $workItem);
    }

    /** @param Item $item */
    public static function from(array $item): ?self
    {
        if (array_key_exists('workflowRequest', $item)) {
            return new self(
                WorkItemKind::Workflow,
                [
                    'instanceId' => $item['workflowRequest']['instanceId'],
                    'completionToken' => $item['completionToken'],
                ],
                WorkflowVersion::recordedIn($item['workflowRequest']['pastEvents']),
            );
        }
        $activity = $item['activityRequest'] ?? null;
        return (
            $activity === null
                ? null
                : new self(WorkItemKind::Activity, [
                    'instanceId' => $activity['workflowInstance']['instanceId'] ?? '',
                    'taskId' => $activity['taskId'],
                    'completionToken' => $item['completionToken'],
                ])
        );
    }

    public function response(\Psr\Http\Message\ResponseInterface $response): WorkItemResult
    {
        if (
            $response->getStatusCode() !== 200
            || $response->getHeaderLine(HttpExecutor::KIND_HEADER) !== $this->kind->value
        ) {
            throw new InvalidDispatchResponse(
                'The app did not return the expected workflow result. Are its workflows registered?',
            );
        }

        try {
            return $this->result((string) $response->getBody());
        } catch (DaprException $invalid) {
            throw new InvalidDispatchResponse($invalid->getMessage(), previous: $invalid);
        }
    }

    private function result(string $bytes): WorkItemResult
    {
        $answer = new Codec()->decode($this->kind->message(), $bytes);
        foreach ($this->fields as $key => $expected) {
            if (($answer[$key] ?? null) !== $expected) {
                throw new DaprException("Workflow response has the wrong {$key}");
            }
        }

        return new WorkItemResult($this->kind, $bytes);
    }

    /**
     * @param ?WorkflowVersion $version the code that failed; what history says when none ran
     */
    public function failed(FailureDetails $failure, ?WorkflowVersion $version = null): WorkItemResult
    {
        $version ??= $this->recorded;

        return WorkItemResult::failed($this->kind, [...$this->fields, ...$version->toMessage()], $failure);
    }
}
