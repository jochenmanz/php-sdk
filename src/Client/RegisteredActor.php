<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * An actor type that the app hosts.
 */
final readonly class RegisteredActor
{
    /** @internal */
    public function __construct(
        public string $type,
        /** Number of active actors. */
        public int $count,
    ) {}
}
