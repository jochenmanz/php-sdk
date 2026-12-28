<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Internal;

use Dapr\Exceptions\DaprThrowable;

/**
 * The files that keep the turns of an actor apart cannot be used, so no turn may start.
 *
 * @internal
 */
final class LockFailure extends \RuntimeException implements DaprThrowable {}
