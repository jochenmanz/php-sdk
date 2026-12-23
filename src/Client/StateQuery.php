<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQuery implements \JsonSerializable
{
    public function __construct(
        public StateQueryFilter $filter,
        public array $sort = [],
        public ?StateQueryPagination $page = null,
    ) {}

    public function jsonSerialize(): array
    {
        $data = [
            'filter' => $this->filter,
        ];
        if ($this->sort !== []) {
            $data['sort'] = $this->sort;
        }
        if ($this->page !== null) {
            $data['page'] = $this->page;
        }
        return $data;
    }
}
