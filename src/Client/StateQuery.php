<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQuery implements \JsonSerializable
{
    /**
     * @param StateQueryFilter|null $filter `null` for every value of the store
     * @param list<StateQuerySort> $sort
     */
    public function __construct(
        public ?StateQueryFilter $filter = null,
        public array $sort = [],
        public ?StateQueryPagination $page = null,
    ) {}

    #[\Override]
    public function jsonSerialize(): object
    {
        $query = [];
        if ($this->filter !== null) {
            $query['filter'] = $this->filter;
        }
        if ($this->sort !== []) {
            $query['sort'] = $this->sort;
        }
        if ($this->page !== null) {
            $query['page'] = $this->page;
        }

        // An object, so that a query without any part is sent as `{}`
        return (object) $query;
    }
}
