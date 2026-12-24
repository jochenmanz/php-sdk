<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\DaprThrowable;

/**
 * Thrown into the orchestrator when an activity or a child workflow fails.
 *
 * It is a RuntimeException with the message `"<errorType>: <errorMessage>"`, so a
 * `catch (\RuntimeException)` around the call keeps working. The properties carry the failure
 * details the protocol recorded.
 */
final class TaskFailedException extends \RuntimeException implements DaprThrowable
{
    public readonly string $errorType;
    public readonly string $errorMessage;
    public readonly ?string $stackTrace;
    public readonly bool $isNonRetriable;
    public readonly ?FailureDetails $innerFailure;

    /**
     * @internal
     *
     * @param string $taskName Name of the activity or child workflow that failed
     * @param TaskKind $taskKind an activity or a child workflow
     */
    public function __construct(
        public readonly string $taskName,
        public readonly TaskKind $taskKind,
        FailureDetails $failure,
    ) {
        parent::__construct($failure->errorType . ': ' . $failure->errorMessage);

        $this->errorType = $failure->errorType;
        $this->errorMessage = $failure->errorMessage;
        $this->stackTrace = $failure->stackTrace;
        $this->isNonRetriable = $failure->isNonRetriable;
        $this->innerFailure = $failure->innerFailure;
    }
}
