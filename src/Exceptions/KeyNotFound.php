<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * The requested state key holds no value: the actor state store has no such key, or the cache has not seen it.
 */
class KeyNotFound extends \RuntimeException implements DaprThrowable {}
