<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The actor has no state under the requested key.
 */
final class KeyNotFound extends \RuntimeException implements DaprThrowable {}
