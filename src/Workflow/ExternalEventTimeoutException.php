<?php

declare(strict_types=1);

namespace Dapr\Workflow;

use Dapr\Exceptions\DaprThrowable;

/**
 * Exception thrown into an orchestrator when an external-event wait times out.
 */
final class ExternalEventTimeoutException extends \RuntimeException implements DaprThrowable
{
    /** @internal */
    public function __construct(
        public readonly string $eventName,
    ) {
        parent::__construct("Timed out waiting for external event '{$eventName}'.");
    }
}
