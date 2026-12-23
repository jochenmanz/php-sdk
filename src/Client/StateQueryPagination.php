<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryPagination implements \JsonSerializable
{
    public function __construct(
        public int $limit,
        #[\SensitiveParameter]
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
