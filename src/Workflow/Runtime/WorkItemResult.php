<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Grpc\Internal\Codec;
use Dapr\Workflow\Runtime\Action\FailOrchestration;

/**
 * The answer to a work item: what kind of work it was, and the encoded request that reports it to the sidecar.
 *
 * @internal
 */
final readonly class WorkItemResult
{
    /** The fields of an answer that say which work item it is for. */
    private const array ADDRESS = ['instanceId', 'taskId', 'completionToken'];

    public function __construct(
        public WorkItemKind $kind,
        public string $message,
    ) {}

    /**
     * The answer that the work failed.
     *
     * @param array<string, mixed> $address the fields that say which work item the answer is for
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
     * This answer as a failure, for a result that the sidecar does not take.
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
