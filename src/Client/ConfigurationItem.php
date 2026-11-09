<?php

declare(strict_types=1);

namespace Dapr\Client;

readonly class ConfigurationItem
{
    public function __construct(
        public string $value,
        public string $version,
        public array $metadata = [],
    ) {}
}
