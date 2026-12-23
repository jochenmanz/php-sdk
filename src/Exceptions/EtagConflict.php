<?php

declare(strict_types=1);

namespace Dapr\Exceptions;

/**
 * A write was rejected because the stored ETag no longer matched the one sent (HTTP 409 from the sidecar).
 *
 * Reload the item and retry, or abort: the value changed concurrently after it was read.
 */
final class EtagConflict extends DaprException
{
    /**
     * @internal
     */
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
