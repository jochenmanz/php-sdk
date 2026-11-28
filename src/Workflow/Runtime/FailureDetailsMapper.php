<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Workflow\Proto;
use Google\Protobuf\StringValue;

/**
 * Turns `FailureDetails` into the `TaskFailureDetails` that goes to the sidecar, for failed activities and failed
 * workflows alike. `HistoryEventMapper` reads the same message in the other direction.
 */
final class FailureDetailsMapper
{
    public static function map(FailureDetails $failure): Proto\TaskFailureDetails
    {
        return new Proto\TaskFailureDetails()
            ->setErrorType(mb_scrub($failure->errorType, 'UTF-8'))
            ->setErrorMessage(mb_scrub($failure->errorMessage, 'UTF-8'))
            ->setIsNonRetriable($failure->isNonRetriable)
            ->setStackTrace(
                $failure->stackTrace !== null
                    ? new StringValue()->setValue(mb_scrub($failure->stackTrace, 'UTF-8'))
                    : null,
            )
            ->setInnerFailure($failure->innerFailure !== null ? self::map($failure->innerFailure) : null);
    }
}
