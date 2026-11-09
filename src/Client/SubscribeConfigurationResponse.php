<?php

declare(strict_types=1);

namespace Dapr\Client;

readonly class SubscribeConfigurationResponse
{
    public function __construct(
        public string $id,
        public array $items,
    ) {}
}
