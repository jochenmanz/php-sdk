<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprThrowable;

/**
 * Thrown into the orchestrator when an activity or a child workflow fails.
 *
 * It is a RuntimeException with the message `"<errorType>: <errorMessage>"`, so a
 * `catch (\RuntimeException)` around the call keeps working. The properties carry the failure
 * details the protocol recorded.
 */
class TaskFailedException extends \RuntimeException implements DaprThrowable
{
    /** @var string Task kind of an activity call */
    public const string ACTIVITY = 'activity';

    /** @var string Task kind of a child workflow call */
    public const string CHILD_WORKFLOW = 'childWorkflow';

    public readonly string $errorType;
    public readonly string $errorMessage;
    public readonly ?string $stackTrace;
    public readonly bool $isNonRetriable;
    public readonly ?FailureDetails $innerFailure;

    /**
     * @param string $taskName Name of the activity or child workflow that failed
     * @param string $taskKind self::ACTIVITY or self::CHILD_WORKFLOW
     */
    public function __construct(
        public readonly string $taskName,
        public readonly string $taskKind,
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
