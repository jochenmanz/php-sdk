<?php

declare(strict_types=1);

namespace Dapr\AppCallback\Internal;

use RuntimeException;
use Throwable;

/**
 * A registered handler threw. The handler maps it to `500`, whatever the original exception's type means elsewhere:
 * a `NotFound` from a topic handler must not become the `404` that makes Dapr drop the message.
 *
 * @internal
 */
final class CallbackFailed extends RuntimeException
{
    public function __construct(Throwable $cause)
    {
        parent::__construct($cause->getMessage(), previous: $cause);
    }

    public function cause(): Throwable
    {
        return $this->getPrevious() ?? $this;
    }
}
