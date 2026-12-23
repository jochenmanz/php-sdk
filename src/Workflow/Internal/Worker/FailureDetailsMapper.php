<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Workflow\FailureDetails;

/**
 * `FailureDetails` as the `TaskFailureDetails` message, in both directions.
 *
 * @internal
 */
final class FailureDetailsMapper
{
    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function toMessage(FailureDetails $failure): array
    {
        return [
            'errorType' => mb_scrub($failure->errorType, 'UTF-8'),
            'errorMessage' => mb_scrub($failure->errorMessage, 'UTF-8'),
            'stackTrace' => $failure->stackTrace === null ? null : ['value' => mb_scrub($failure->stackTrace, 'UTF-8')],
            'isNonRetriable' => $failure->isNonRetriable,
            'innerFailure' => $failure->innerFailure === null ? null : self::toMessage($failure->innerFailure),
        ];
    }

    /**
     * @param array<string, mixed>|null $message null for a failure the sidecar has no details of
     */
    public static function fromMessage(?array $message): FailureDetails
    {
        if ($message === null) {
            return new FailureDetails('ActivityFailed', 'Activity failed');
        }
        /**
         * @var array{
         *     errorType: string,
         *     errorMessage: string,
         *     stackTrace?: array{value: string},
         *     innerFailure?: array<string, mixed>,
         *     isNonRetriable: bool,
         * } $message
         */
        $inner = $message['innerFailure'] ?? null;

        return new FailureDetails(
            errorType: $message['errorType'],
            errorMessage: $message['errorMessage'],
            stackTrace: $message['stackTrace']['value'] ?? null,
            isNonRetriable: $message['isNonRetriable'],
            innerFailure: $inner === null ? null : self::fromMessage($inner),
        );
    }
}
