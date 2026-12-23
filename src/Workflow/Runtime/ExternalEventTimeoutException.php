<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprThrowable;

/**
 * Exception thrown into an orchestrator when an external-event wait times out.
 */
class ExternalEventTimeoutException extends \RuntimeException implements DaprThrowable
{
    public function __construct(
        public readonly string $eventName,
    ) {
        parent::__construct("Timed out waiting for external event '{$eventName}'.");
    }
}
