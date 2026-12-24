<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\Internal\GrpcException;
use Dapr\Grpc\Internal\Codec;
use Dapr\Grpc\Internal\GrpcStatus;
use Dapr\Workflow\FailureDetails;
use Dapr\Workflow\Internal\Action\FailOrchestration;

/**
 * Encoded response to a work item: its kind and the protobuf payload reporting the outcome to the sidecar.
 *
 * @internal
 */
final readonly class WorkItemResult
{
    /** Fields that survive when a response is replaced: they identify its work item and the code that ran. */
    private const array ADDRESS = ['instanceId', 'taskId', 'completionToken', 'version'];

    /**
     * @param bool $endsRun whether the workflow ends with it, or continues as new
     */
    public function __construct(
        public WorkItemKind $kind,
        public string $message,
        public bool $endsRun = false,
    ) {}

    /**
     * Build a failure response for the work item.
     *
     * @param array<string, mixed> $address fields identifying the work item, and the version for a workflow
     */
    public static function failed(WorkItemKind $kind, array $address, FailureDetails $failure): self
    {
        return new self(
            $kind,
            new Codec()->encode($kind->message(), [
                ...$address,
                ...match ($kind) {
                    WorkItemKind::Activity => ['failureDetails' => FailureDetailsMapper::toMessage($failure)],
                    WorkItemKind::Workflow => ['actions' => [WorkflowActionMapper::map(
                        0,
                        new FailOrchestration($failure),
                    )]],
                },
            ]),
            endsRun: $kind === WorkItemKind::Workflow,
        );
    }

    /**
     * Ignore stale completions. Only a confirmed message-size rejection warrants replacing the result.
     * Other errors must reach the session's reconnect and authentication handling.
     */
    public function refused(GrpcException $failure): ?self
    {
        if (in_array($failure->status, [GrpcStatus::NOT_FOUND, GrpcStatus::ALREADY_EXISTS], true)) {
            return null;
        }
        if (
            $failure->status !== GrpcStatus::RESOURCE_EXHAUSTED
            || !str_contains($failure->getMessage(), 'received message larger than max')
        ) {
            throw $failure;
        }
        $reason = "The result is too large for the sidecar: {$failure->getMessage()}";
        $answer = new Codec()->decode($this->kind->message(), $this->message);

        return self::failed(
            $this->kind,
            array_intersect_key($answer, array_flip(self::ADDRESS)),
            new FailureDetails('ResultRefused', $reason, isNonRetriable: true),
        );
    }
}
