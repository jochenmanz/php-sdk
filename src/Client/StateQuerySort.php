<?php

declare(strict_types=1);

namespace Dapr\Client;

final readonly class StateQuerySort implements \JsonSerializable
{
    /**
     * @param string $key path of a field of the value, such as `person.org`
     */
    public function __construct(
        public string $key,
        public SortOrder $order = SortOrder::Ascending,
    ) {}

    /**
     * @return array{key: string, order: SortOrder}
     */
    #[\Override]
    public function jsonSerialize(): array
    {
        return ['key' => $this->key, 'order' => $this->order];
    }
}
