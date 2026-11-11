<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

/**
 * The failure details the protocol records for a failed activity or child workflow
 * (`TaskFailureDetails`), including the failure that caused it.
 */
final readonly class FailureDetails
{
    public function __construct(
        public string $errorType,
        public string $errorMessage,
        public ?string $stackTrace = null,
        public bool $isNonRetriable = false,
        public ?self $innerFailure = null,
    ) {}

    /**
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

    /**
     * Build the details from the `failureDetails` array of a `taskFailed` or `childWorkflowInstanceFailed`
     * history event. History without details keeps the generic activity failure.
     *
     * @param array<array-key, mixed> $details
     */
    public static function fromHistory(array $details): self
    {
        return new self(
            errorType: (string) ($details['errorType'] ?? 'ActivityFailed'),
            errorMessage: (string) ($details['errorMessage'] ?? 'Activity failed'),
            stackTrace: ($details['stackTrace'] ?? null) !== null ? (string) $details['stackTrace'] : null,
            // Preserve PHP's protocol-value coercion for this optional history field.
            // @mago-expect analysis:mixed-operand — History data is decoded dynamically; preserve its existing boolean cast.
            isNonRetriable: (bool) ($details['isNonRetriable'] ?? false),
            innerFailure: is_array($details['innerFailure'] ?? null)
                ? self::fromHistory($details['innerFailure'])
                : null,
        );
    }
}
