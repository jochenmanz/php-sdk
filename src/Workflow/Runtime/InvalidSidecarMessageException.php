<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprThrowable;

/**
 * A message from the sidecar breaks the protocol, for example a history event whose type names a
 * payload that is missing. The sidecar never sends one; the exception marks a protocol or version
 * mismatch.
 */
final class InvalidSidecarMessageException extends \UnexpectedValueException implements DaprThrowable {}
