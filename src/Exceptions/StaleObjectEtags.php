<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A first-write save of an object that was already saved since it was loaded. The save spent the ETags it loaded, and
 * Dapr does not return new ones, so the store would reject the next save as a concurrent modification.
 */
class StaleObjectEtags extends SaveStateFailure
{
    public function __construct(string $class)
    {
        parent::__construct(
            "{$class} was saved since it was loaded, so its ETags are spent. Call loadObject() again before saving it with first-write consistency.",
        );
    }
}
