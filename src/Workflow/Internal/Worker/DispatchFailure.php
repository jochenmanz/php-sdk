<?php

declare(strict_types=1);

namespace Dapr\Workflow\Internal\Worker;

use Dapr\Exceptions\DaprException;

/** @internal The worker must leave this session so the sidecar can redeliver the item. */
final class DispatchFailure extends DaprException
{
    public static function isPermanent(?int $status): bool
    {
        return $status !== null && $status >= 400 && $status < 500 && !in_array($status, [408, 425, 429], true);
    }

    public function __construct(
        DaprException $cause,
        public readonly bool $permanent,
    ) {
        parent::__construct(
            'Workflow dispatch failed: ' . $cause->getMessage(),
            previous: $cause,
            statusCode: $cause->getStatusCode(),
        );
    }
}
