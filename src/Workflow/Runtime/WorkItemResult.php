<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Runtime\Action\FailOrchestration;

/**
 * Encoded response to a work item: its kind and the protobuf payload reporting the outcome to the sidecar.
 *
 * @internal
 */
final readonly class WorkItemResult
{
    /** Fields identifying the work item a response belongs to. */
    private const array ADDRESS = ['instanceId', 'taskId', 'completionToken'];

    public function __construct(
        public WorkItemKind $kind,
        public string $message,
    ) {}

    /**
     * Build a failure response for the work item.
     *
     * @param array<string, mixed> $address fields identifying the work item
     */
    public static function failed(WorkItemKind $kind, array $address, FailureDetails $failure): self
    {
        return new self($kind, new Codec()->encode($kind->message(), [
            ...$address,
            ...match ($kind) {
                WorkItemKind::Activity => ['failureDetails' => FailureDetailsMapper::toMessage($failure)],
                WorkItemKind::Workflow => ['actions' => [WorkflowActionMapper::map(
                    0,
                    new FailOrchestration($failure),
                )]],
            },
        ]));
    }

    /**
     * Convert this response into a non-retriable failure when the sidecar rejects the result.
     */
    public function refused(string $reason): self
    {
        $answer = new Codec()->decode($this->kind->message(), $this->message);

        return self::failed(
            $this->kind,
            array_intersect_key($answer, array_flip(self::ADDRESS)),
            new FailureDetails('ResultRefused', $reason, isNonRetriable: true),
        );
    }
}
