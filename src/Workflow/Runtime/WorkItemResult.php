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
    public function __construct(
        public WorkItemKind $kind,
        public string $message,
    ) {}

    /**
     * The answer that the same work failed, for a result that cannot be reported.
     */
    public function asFailure(string $reason): self
    {
        $codec = new Codec();
        $type = $this->kind->message();
        $answer = $codec->decode($type, $this->message);
        $failure = new FailureDetails('ResultRefused', $reason, isNonRetriable: true);
        unset($answer['result'], $answer['customStatus']);
        $outcome = match ($this->kind) {
            WorkItemKind::Activity => ['failureDetails' => FailureDetailsMapper::toMessage($failure)],
            WorkItemKind::Workflow => ['actions' => [WorkflowActionMapper::map(0, new FailOrchestration($failure))]],
        };

        return new self($this->kind, $codec->encode($type, [...$answer, ...$outcome]));
    }
}
