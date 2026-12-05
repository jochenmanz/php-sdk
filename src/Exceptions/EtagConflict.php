<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A write was refused because the stored ETag no longer matches the one the caller sent (HTTP 409 from the sidecar).
 *
 * Read the item again and retry, or give up: the stored value changed after the caller read it.
 */
class EtagConflict extends DaprException
{
    public static function from(DaprException $failure): self
    {
        return new self(
            $failure->getMessage(),
            (int) $failure->getCode(),
            $failure,
            $failure->getDaprErrorCode(),
            $failure->getStatusCode(),
            $failure->getResponseBody(),
        );
    }
}
