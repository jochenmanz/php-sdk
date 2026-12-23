<?php

declare(strict_types=1);

namespace Dapr\Exceptions\Http;

use Dapr\Exceptions\DaprThrowable;
use Exception;

/**
 * A callback of the sidecar that the app cannot serve.
 */
abstract class HttpException extends Exception implements DaprThrowable {}
