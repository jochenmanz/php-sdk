<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * Attempted a first-write save on an object whose loaded ETags were already spent by a previous save.
 * Dapr does not return new ETags on write, so the store would reject the save as a conflict.
 */
final class StaleObjectEtags extends SaveStateFailure
{
    public function __construct(string $class)
    {
        parent::__construct(
            "{$class} was saved since it was loaded, so its ETags are spent. Call loadObject() again before saving it with first-write consistency.",
        );
    }
}
