<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\DaprThrowable;

/**
 * The worker does not have the workflow or activity that Dapr asked for, or its class cannot be called. A workflow that calls
 * such an activity finds the name of this class in {@see TaskFailedException::$errorType}.
 */
final class NotRegisteredException extends \RuntimeException implements DaprThrowable
{
    /** @internal */
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
