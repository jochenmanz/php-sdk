<?php

declare(strict_types=1);

namespace Dapr\Bridge\Symfony\Cache\Internal;

/**
 * What comes before every key of a cache pool until the pool is cleared. An object, because Symfony clones the pool for each
 * namespace, and all of them are cleared together.
 *
 * @internal
 */
final class PoolVersion
{
    /** Null until it has been read. */
    public ?string $value = null;
}
