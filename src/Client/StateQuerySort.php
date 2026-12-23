<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQuerySort implements \JsonSerializable
{
    public function __construct(
        public string $key,
        public string $order = 'ASC',
    ) {}

    public function jsonSerialize(): array
    {
        return [
            'key' => $this->key,
            'order' => $this->order,
        ];
    }
}
