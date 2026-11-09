<?php

declare(strict_types=1);

namespace Dapr\Client;

readonly class StateQueryPagination implements \JsonSerializable
{
    public function __construct(
        public int $limit,
        public ?string $token = null,
    ) {}

    public function jsonSerialize(): array
    {
        $data = ['limit' => $this->limit];
        if ($this->token !== null) {
            $data['token'] = $this->token;
        }
        return $data;
    }
}
