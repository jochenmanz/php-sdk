<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQueryPagination implements \JsonSerializable
{
    /**
     * @param string|null $token {@see StateQueryResponse::$token} of the previous page; `null` for the first page
     */
    public function __construct(
        public int $limit,
        #[\SensitiveParameter]
        public ?string $token = null,
    ) {}

    /**
     * @return array{limit: int, token?: string}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return $this->token === null ? ['limit' => $this->limit] : ['limit' => $this->limit, 'token' => $this->token];
    }
}
