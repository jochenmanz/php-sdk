<?php

declare(strict_types=1);

namespace Dapr\Client;

#[\AllowDynamicProperties]
class RegisteredComponent
{
    public function __construct(
        public string $name,
        public string $type,
        public string $version,
    ) {}
}
