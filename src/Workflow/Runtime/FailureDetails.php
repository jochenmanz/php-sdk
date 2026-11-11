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
     * Build the details from the `failureDetails` array of a `taskFailed` or `childWorkflowInstanceFailed`
     * history event. History without details keeps the generic activity failure.
     *
     * @param array<string, mixed> $details
     */
    public static function fromHistory(array $details): self
    {
        $inner = $details['innerFailure'] ?? null;

        return new self(
            errorType: (string) ($details['errorType'] ?? 'ActivityFailed'),
            errorMessage: (string) ($details['errorMessage'] ?? 'Activity failed'),
            stackTrace: isset($details['stackTrace']) ? (string) $details['stackTrace'] : null,
            isNonRetriable: (bool) ($details['isNonRetriable'] ?? false),
            innerFailure: is_array($inner) ? self::fromHistory($inner) : null,
        );
    }
}
