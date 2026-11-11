<?php

declare(strict_types=1);

namespace Dapr\Client;

/**
 * Class RegisteredActor
 * @package Dapr\Client
 */
#[\AllowDynamicProperties]
class RegisteredActor
{
    public function __construct(
        public string $type,
        public int $count,
    ) {}
}
