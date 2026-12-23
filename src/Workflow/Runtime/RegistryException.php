<?php

declare(strict_types=1);

namespace Dapr\Workflow\Runtime;

use Dapr\Exceptions\DaprThrowable;

/**
 * A workflow or activity could not be registered or looked up in the {@see Registry}: its name is taken, none can be
 * derived, the registry is frozen because a worker already ran, or the sidecar requested a name that is not
 * registered.
 */
class RegistryException extends \RuntimeException implements DaprThrowable {}
