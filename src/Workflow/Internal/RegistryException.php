<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal;

use Dapr\Exceptions\DaprThrowable;

/**
 * The sidecar asked for a workflow or an activity that is not registered, or whose class cannot be called.
 *
 * @internal
 */
class RegistryException extends \RuntimeException implements DaprThrowable {}
