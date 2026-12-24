<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\DaprThrowable;

/**
 * The registry has the workflow, but not the version that an instance started with.
 *
 * @internal
 */
final class VersionNotAvailable extends \RuntimeException implements DaprThrowable {}
