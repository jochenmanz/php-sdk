<?php

declare(strict_types=1);

namespace Dapr\Workflow;

/**
 * The failure details the protocol records for a failed activity or child workflow
 * (`TaskFailureDetails`), including the failure that caused it.
 */
final readonly class FailureDetails
{
    /** @internal */
    public function __construct(
        public string $errorType,
        public string $errorMessage,
        public ?string $stackTrace = null,
        public bool $isNonRetriable = false,
        public ?self $innerFailure = null,
    ) {}

    /**
     * @internal
     *
     * The details the worker reports for an exception that escaped an activity or an orchestrator.
     */
    public static function fromThrowable(\Throwable $error): self
    {
        return new self(
            errorType: $error::class,
            errorMessage: $error->getMessage(),
            stackTrace: $error->getTraceAsString(),
            isNonRetriable: $error instanceof NonRetriableException,
        );
    }
}
