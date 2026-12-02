<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprThrowable;

/** A failure that must never be retried, including when a retry policy is configured. */
class NonRetriableException extends \RuntimeException implements DaprThrowable {}
