<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Internal;

use Dapr\Exceptions\DaprThrowable;
use Exception;

/**
 * A callback of the sidecar that the app cannot serve.
 *
 * @internal
 */
abstract class HttpException extends Exception implements DaprThrowable {}
