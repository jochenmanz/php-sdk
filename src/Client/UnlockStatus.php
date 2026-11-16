<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * What the sidecar answered to an unlock request.
 */
enum UnlockStatus: string
{
    case Success = 'SUCCESS';
    case LockDoesNotExist = 'LOCK_DOES_NOT_EXIST';
    case LockBelongsToOthers = 'LOCK_BELONGS_TO_OTHERS';
    case InternalError = 'INTERNAL_ERROR';

    /**
     * Reads the sidecar's `status`, as its number or its name; anything else is an internal error.
     */
    public static function fromSidecar(mixed $status): self
    {
        return match (true) {
            $status === 0 => self::Success,
            $status === 1 => self::LockDoesNotExist,
            $status === 2 => self::LockBelongsToOthers,
            is_string($status) => self::tryFrom($status) ?? self::InternalError,
            default => self::InternalError,
        };
    }
}
