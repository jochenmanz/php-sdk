<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache;

/**
 * A key outside the characters PSR-6 guarantees. PSR-6 requires its own exception interface here, which callers such as
 * Symfony's cache decorators catch.
 *
 * @internal
 */
final class InvalidCacheKey extends \InvalidArgumentException implements
    \Psr\Cache\InvalidArgumentException,
    \Dapr\Exceptions\DaprThrowable {}
