<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Internal;

use Dapr\Exceptions\DaprThrowable;

/**
 * The actor has no state under the requested key.
 *
 * @internal
 */
final class KeyNotFound extends \RuntimeException implements DaprThrowable {}
